<?php
declare(strict_types=1);
namespace Omnigo;

/** One published projection for the calendar and the overview. */
final class UpcomingPaymentForecast
{
    public function __construct(private Database $db) {}

    public function read(int $company,array $payments,array $channels,array $allowed,string $channel='all',
        bool $manage=false,bool $capture=false): array
    {
        $scope = array_values(array_unique($channel==='all'?$allowed:array_intersect($allowed,[$channel])));
        $active = array_column(array_filter($channels,static fn(array $row): bool => $row['status']==='active'),'name');
        $connected = array_intersect($scope,$active);
        $today = (new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
        $official = (new UpcomingPayoutStore($this->db))->rows($company,$connected,$today);
        $panel = (new UpcomingPanelPayoutStore($this->db))->snapshot($company,$connected,$today);
        $snapshot = UpcomingPayments::snapshot($payments,$scope,$today,[...$official,...$panel['rows']],$panel['coverage']);
        $review = null;
        if (UpcomingPayoutReviewStore::available($this->db)) {
            $review = $manage && $capture
                ? (new UpcomingPayoutReviewService($this->db))->observe($company)
                : (new UpcomingPayoutReviewStore($this->db))->report($company,$today);
        }
        $historicalManual = null;
        $periodItems = [];
        foreach ($review['items']??$snapshot['items'] as $item) {
            if (!in_array($item['channel'],$allowed,true)) continue;
            // Past review snapshots are immutable. Resolve manual amounts from the current
            // payment, and let the destination period supply a rescheduled entry.
            if ($item['source']==='manual' && $item['date']<$today) {
                if ($historicalManual===null) {
                    $past=array_filter($payments,static fn(array $payment):bool=>
                        ($payment['status']??null)==='pending' && ($payment['expectedDate']??'')<$today);
                    $historicalManual=array_column(UpcomingPayments::snapshot($past,$allowed,'0001-01-01')['items'],null,'id');
                }
                $current=$historicalManual[$item['id']]??null;
                if (!$current || $current['date']!==$item['date'] || $current['channel']!==$item['channel']) continue;
                $item=$current;
            }
            unset($item['sourceConnection']);
            $periodItems[] = $item;
        }
        $periodItems=(new UpcomingPayoutAdjustment($this->db))->apply($company,$periodItems,$manage,$payments,$today);
        $periodItems=UpcomingPaymentReceipt::project($periodItems,$payments,$allowed);
        $forecast = UpcomingPayments::projection(['items'=>$periodItems,'paidThisMonthCents'=>$snapshot['paidThisMonthCents']],$scope,$today);
        $forecast['periodItems'] = $periodItems;
        $forecast['manualEntryChannels'] = array_values(array_intersect(array_column(UpcomingPayoutSource::PANEL_CHANNELS,'channel'),$connected));
        $forecast['manualForecastChannels'] = $this->manualForecastChannels($company,$connected,$official);
        if ($manage) {
            foreach($forecast['periodItems'] as &$item)if(isset($item['adjustmentRevision']))$item['receiptRevision']=hash('sha256',$company."\0".$item['adjustmentRevision']);
            unset($item);
            $forecast['recordChannels'] = UpcomingManualPayout::channels($this->db,$company,$channels);
            $forecast['manualChannels'] = UpcomingManualPayout::forecastChannels($this->db,$company,$forecast['recordChannels']);
            $manualIds=array_column(array_filter($periodItems,static fn(array $item): bool=>$item['source']==='manual'),'id');
            $receiptIds=array_column(array_filter($periodItems,static fn(array $item):bool=>isset($item['recordId'])),'recordId');
            $forecast['manualRecords']=array_values(array_filter($payments,static fn(array $item): bool=>in_array($item['id'],[...$manualIds,...$receiptIds],true)));
            $forecast['sourceWarnings'] = (new MarketplaceServiceHealth($this->db))->payoutWarnings($company,array_intersect($allowed,$active));
            if ($review !== null) $forecast['pendingChanges'] = array_values(array_filter($review['pendingChanges'],static fn(array $item): bool =>
                in_array($item['channel'],$scope,true)));
        }
        return $forecast;
    }

    private function manualForecastChannels(int $company,array $active,array $official): array
    {
        if (!CustomerSetupSelection::hasManual($this->db,$company,'payoutEstimates')) return [];
        $store = new UpcomingPayoutStore($this->db);
        // Only current, connection-scoped forecasts count. Paid orders and historical earnings do not.
        $automatic = array_fill_keys(array_column($official,'channel'),true);
        $health = new MarketplaceServiceHealth($this->db);
        $channels = [];
        $sources = UpcomingPayoutSource::PANEL_CHANNELS+['trendyol'=>['channel'=>'Trendyol']];
        foreach ($sources as $provider=>['channel'=>$channel]) {
            if (!in_array($channel,$active,true) || isset($automatic[$channel]) || !$store->connection($company,$provider)) continue;
            if ($health->hasPublishedPanelForecast($company,$provider)) continue;
            if($provider==='koctas'&&MarketplaceFinanceRead::latest($this->db,$company,$provider))continue;
            $job = UpcomingPayoutAdapter::JOBS[$provider]??null;
            // A panel-assisted source remains manual until its automatic job is scheduled.
            if ($job!==null && $this->db->one('SELECT id FROM jobs WHERE company_id=? AND provider=?',[$company,$job])) continue;
            $channels[] = $channel;
        }
        return $channels;
    }
}

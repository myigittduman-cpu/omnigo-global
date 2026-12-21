<?php
declare(strict_types=1);
namespace Omnigo;

final class ReportPeriod
{
    public static function historyStart(Database $db,int $company,array $channels,string $today,?HistoricalSalesArchive $archive=null): string
    {
        $providers=array_intersect_key(MarketplaceSalesSummary::REPORT_PROVIDERS,array_flip(array_column($channels,'name')));
        if(!$providers)return substr($today,0,7).'-01';
        $archive??=new HistoricalSalesArchive($db);
        $zone=new \DateTimeZone('Europe/Istanbul');
        $end=new \DateTimeImmutable($today.' 23:59:59',$zone);
        $first=new \DateTimeImmutable('0001-01-01',$zone);
        $dates=[];
        $kinds=array_map(static fn($provider)=>'sync_'.$provider,array_values($providers));
        $states=array_column($db->all('SELECT kind,payload FROM records WHERE company_id=? AND kind IN ('.implode(',',array_fill(0,count($kinds),'?')).')',[$company,...$kinds]),'payload','kind');
        foreach($providers as $provider){
            $state=$provider==='shopify'?ShopifySales::state($db,$company):json_decode($states['sync_'.$provider]??'{}',true,64,JSON_THROW_ON_ERROR);
            if(DirectOrderSales::supports($provider))$state=DirectOrderSales::state($db,$company,$provider);
            if($provider==='hepsiburada')$state=HepsiburadaSalesOrders::reportingState($state);
            if(!empty($state['startDate']))$dates[]=SalesCalendar::day($state['startDate']);
            $snapshot=$archive->snapshot($company,$provider,$first,$end);
            if($snapshot)$dates[]=$snapshot['from']->setTimezone($zone)->format('Y-m-d');
        }
        return $dates?min($today,...$dates):substr($today,0,7).'-01';
    }

    public static function isHistory(string $from,string $to,Database $db,int $company,array $user,string $channel='all',?string $today=null,?HistoricalSalesArchive $archive=null): bool
    {
        Validation::date($from);Validation::date($to);
        if($to!==($today??SalesCalendar::day('now'))||$from>=(new \DateTimeImmutable($to))->modify('-365 days')->format('Y-m-d'))return false;
        $channels=CustomerMarketplaces::pageChannels($db,$company,$user,$channel);
        $channels=array_filter($channels,static fn($row)=>MarketplaceVisibility::visible($row['name'])&&($user['role']==='admin'||$row['status']==='active'||!empty($row['historical'])));
        return $from===self::historyStart($db,$company,$channels,$to,$archive);
    }

    public static function range(string $from,string $to,bool $historyPreset=false): array
    {
        Validation::date($from);Validation::date($to);
        $zone=new \DateTimeZone('Europe/Istanbul');
        $start=new \DateTimeImmutable($from.' 00:00:00',$zone);$end=new \DateTimeImmutable($to.' 23:59:59',$zone);
        if($from>$to||($start->diff($end)->days>365&&!$historyPreset)) Http::fail(400,'En fazla bir yıllık geçerli bir tarih aralığı seçin.');
        return [$start,$end];
    }
    public static function previous(string $from,string $to,bool $historyPreset=false): array
    {
        [$start,$end]=self::range($from,$to,$historyPreset);
        if($start->format('d')==='01'&&$start->format('Y-m')===$end->format('Y-m')) {
            $first=$start->modify('first day of previous month');
            $day=$end->format('d')===$end->format('t')?(int)$first->format('t'):min((int)$end->format('d'),(int)$first->format('t'));
            return [$first->format('Y-m-d'),$first->setDate((int)$first->format('Y'),(int)$first->format('m'),$day)->format('Y-m-d')];
        }
        $days=(int)$start->diff($end)->days+1;
        return [$start->modify('-'.$days.' days')->format('Y-m-d'),$start->modify('-1 day')->format('Y-m-d')];
    }
}

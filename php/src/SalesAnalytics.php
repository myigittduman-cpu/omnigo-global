<?php
declare(strict_types=1);
namespace Omnigo;

/** Range reporting reads local snapshots and never calls a marketplace from an HTTP request. */
final class SalesAnalytics
{
    public function __construct(
        private Database $db,
        private ?UndeliveredSalesReader $projection=null,
        private ?HistoricalSalesArchive $archive=null,
        private ?ClosingCancellationEvidence $closingEvidence=null,
        private ?string $statementDirectory=null,
        private ?DeliveryCipher $decisionCipher=null,
        private ?array $decisionReceipts=null,
        private ?ManualSalesTotals $manualTotals=null
    ) {}
    public function report(array $user,int $company,string $channel,string $from,string $to,int $page=0,int $limit=25,?\DateTimeImmutable $cutoff=null,bool $historyPreset=false,?SalesProvinceReport $map=null,bool $summaryOnly=false): array
    {
        Validation::date($from);Validation::date($to);
        $zone=new \DateTimeZone('Europe/Istanbul');
        $start=new \DateTimeImmutable($from.' 00:00:00',$zone);$end=new \DateTimeImmutable($to.' 23:59:59.999999',$zone);
        if ($from>$to || ($start->diff($end)->days>365&&!$historyPreset) || $page<0 || $page>2000 || $limit<1 || $limit>5000) Http::fail(400,'En fazla bir yıllık geçerli bir tarih aralığı seçin.');
        if ($cutoff!==null && $cutoff<$end) $end=$cutoff;
        $customerView=$user['role']==='client';
        $closing=ClosingSales::open($this->db,$company,$start,$end,$customerView,$this->statementDirectory);
        $web=$channel===ClosingSales::WEB&&$user['role']==='admin'?$closing?->webEntry():null;
        $channels=CustomerMarketplaces::pageChannels($this->db,$company,$user,$channel);
        $matched=array_values(array_filter($channels,fn($row)=>$row['name']===$channel&&($user['role']==='admin'||$row['status']==='active'||!empty($row['historical']))));
        if (!$matched&&!$web) Http::fail(404,'Pazaryeri bulunamadı.');
        $base=['channel'=>$channel,'from'=>$from,'to'=>$to,'available'=>false,'products'=>[],'topProducts'=>[],'page'=>$page,'hasMore'=>false];
        $provider=$web?'vizyona-web':(MarketplaceSalesSummary::REPORT_PROVIDERS[$channel]??null);
        if ($provider===null) return [...$base,'message'=>'Bu pazaryerinin günlük satış ve ürün aktarımı henüz hazır değil.'];
        $read=function() use($company,$base,$start,$end,$from,$to,$page,$limit,$provider,$customerView,$map,$channel,$closing,$web,$summaryOnly) {
            $closed=$closing?->includes($channel)===true;
            $onlyClosed=$closed&&$from>=ClosingSales::MONTH.'-01'&&$to<=ClosingSales::MONTH.'-31';
            $direct=DirectOrderSales::supports($provider);
            $state=$web?[]:$this->salesState($company,$provider);
            if($web)$state=['startDate'=>$start->format(DATE_ATOM),'watermark'=>$end->format('Y-m-d\TH:i:s.uP')];
            $hasLive=!empty($state['watermark'])&&!empty($state['startDate'])&&!isset($state['scanEnd']);
            $liveStart=$hasLive?new \DateTimeImmutable($state['startDate']):null;
            $liveEnd=$hasLive?new \DateTimeImmutable($state['watermark']):null;
            $archive=(!$hasLive||$start<$liveStart)?($this->archive??=new HistoricalSalesArchive($this->db))->snapshot($company,$provider,$start,$end):null;
            $useLive=$hasLive&&$liveStart<=$end&&$liveEnd>=$start;
            $useArchive=$archive!==null&&(!$useLive||$liveStart>$archive['from']);
            if (!$useLive&&!$useArchive&&!$onlyClosed) {
                if (isset($state['scanEnd'])) return [...$base,'message'=>'Satış aktarımı tamamlanıyor. Bir sonraki kontrolde tekrar deneyebilirsiniz.'];
                if (!$hasLive) return [...$base,'message'=>'İlk satış aktarımı bekleniyor.'];
                return [...$base,'message'=>'Seçilen tarihler için aktarılmış sipariş verisi bulunmuyor.','coverageFrom'=>SalesCalendar::day($state['startDate']),'asOf'=>$state['watermark']];
            }
            if($direct&&$useArchive)$state=DirectOrderSales::includeVerifiedHistory($state,$archive);
            $coverageStart=$useArchive?$archive['from']:$liveStart;
            $archiveEnd=$useArchive?$archive['untilExclusive']->modify('-1 microsecond'):null;
            $coverageEnd=$useLive?$liveEnd:$archiveEnd;
            if($onlyClosed){
                $coverageStart=$start;
                $coverageEnd=$end;
            }
            $separateCoverage=$useLive&&$useArchive&&$liveStart>$archive['untilExclusive'];
            $archiveLimit=$useLive&&$useArchive?min($liveStart,$archive['untilExclusive']):($archive['untilExclusive']??null);
            $unverifiedDays=[];
            if($useArchive) {
                foreach($archive['unverifiedOrderTimes']??[] as $at) {
                    $time=new \DateTimeImmutable($at);
                    if($time>=$start&&$time<=$end&&$time<$archiveLimit)$unverifiedDays[SalesCalendar::day($at)]=true;
                }
            }
            $refundsVerified=$direct
                ? !$separateCoverage&&!$unverifiedDays&&$coverageStart<=$start&&DirectOrderSales::refundsVerified($state,$from,$to)
                : (!$useLive||$provider!=='idefix'||($state['refundsVerified']??false)===true)
                &&(!$useArchive||$archive['refundsVerified']===true);
            $totals=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,'salesOrders'=>0,'orderedUnits'=>0,'soldUnits'=>0];$products=[];$missing=0;$unknownQuantities=0;$days=[];
            if($onlyClosed){
                $refundsVerified=true;
                $separateCoverage=false;
                $unverifiedDays=[];
            }
            $policy=$to>=SalesPolicy::START?new SalesPolicy($this->db,$company,$provider,$customerView,$this->decisionCipher,$this->decisionReceipts):null;
            $policyPeriod=$from>=SalesPolicy::START;
            if(($closed||$policyPeriod)&&!$customerView)$totals+=['closingBreakdown'=>true,'panelCancellationCents'=>0];
            $unresolved=0;
            $entries=$web?[$web]:$this->reportOrders($company,$provider,$useLive?$liveStart:null,$useArchive?$archive['orders']:[],$archiveLimit,$start,$end);
            if($closed&&!$web)$entries=$closing->entries($channel,$entries);
            foreach ($entries as $entry) {
                if($provider==='amazontr')$entry=DirectOrderSales::refundEntry($state,$entry);
                $order=$entry['order'];
                $created=new \DateTimeImmutable($order['createdAt']);
                $approved=!empty($entry['closedSale']);
                if ($created<$start||$created>$end||(!$approved&&($created>$coverageEnd||$created<$coverageStart))||$order['orders']===0) continue;
                if($policy&&!$approved){
                    $entry=$policy->apply($entry);
                    $order=$entry['order'];
                    $approved=!empty($entry['closedSale']);
                    $unresolved+=$entry['unclassifiedCents']??0;
                }
                if($map!==null){
                    $map->add($channel,$provider,$entry['source'],$order,$customerView);
                    continue;
                }
                $sourceAmounts=SourceSalesAmounts::order($provider,$entry['source']);
                SalesCalendar::add($totals,$order);SourceSalesAmounts::add($totals,$sourceAmounts);
                $turnover=TurnoverAmounts::order($provider,$entry['source']);
                if($approved&&$customerView)$turnover['salesTurnoverCents']=$order['netCents'];
                TurnoverAmounts::add($totals,$turnover);
                if(!$customerView&&$this->closingEvidence!==null&&($turnover['cancelledTurnoverCents']??0)>0){
                    $this->closingEvidence->observe($provider,$entry['source']);
                }
                $day=SalesCalendar::day($order['createdAt']);$days[$day]??=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,'salesOrders'=>0];SalesCalendar::add($days[$day],$order);SourceSalesAmounts::add($days[$day],$sourceAmounts);TurnoverAmounts::add($days[$day],$turnover);
                if($approved&&!$customerView){
                    $totals+=['closingBreakdown'=>true,'panelCancellationCents'=>0];
                    $totals['panelCancellationCents']+=$entry['panelCancellationCents'];
                    $days[$day]+= ['closingBreakdown'=>true,'panelCancellationCents'=>0];
                    $days[$day]['panelCancellationCents']+=$entry['panelCancellationCents'];
                }
                $salesOrders=$entry['salesOrders']??TurnoverAmounts::activeOrders($entry['source']);
                $totals['salesOrders']+=$salesOrders;$days[$day]['salesOrders']+=$salesOrders;
                foreach(TurnoverAmounts::orderCounts($entry['source']) as $field=>$count){
                    $totals[$field]+=$count;
                    $days[$day][$field]+=$count;
                }
                if($summaryOnly)continue;
                $units=$customerView?($approved?SalesUnitTotals::quantity($order,'netQuantity'):SalesUnitTotals::activeOrder($entry['source'])):SalesUnitTotals::quantity($entry['source'],'quantity');
                $totals['orderedUnits']=SalesUnitTotals::add($totals['orderedUnits'],$units);
                $totals['soldUnits']=SalesUnitTotals::add($totals['soldUnits'],$customerView?$units:SalesUnitTotals::quantity($order,'netQuantity'));
                if (!isset($order['products'])) {$missing++;continue;}
                foreach ($order['products'] as $index=>$product) {
                    $key=hash('sha256',($product['sku']!==''?'sku:'.$product['sku']:'name:'.$product['title']));
                    if (!isset($products[$key])) $products[$key]=['sku'=>$product['sku'],'title'=>$product['title'],'imageUrl'=>KoctasProductMapper::imageUrl($product['imageUrl']??null),'quantity'=>0,'netQuantity'=>0,'grossCents'=>0,'cancelCents'=>0,'returnCents'=>0,'netCents'=>0,...SourceSalesAmounts::ZERO];
                    $sourceProduct=$entry['source']['products'][$index];
                    if($customerView)$product['quantity']=$product['netQuantity']=$approved?$sourceProduct['netQuantity']:SalesUnitTotals::activeLine($sourceProduct);
                    $products[$key]+=TurnoverAmounts::ZERO;
                    $lineTurnover=TurnoverAmounts::order($provider,['grossCents'=>$sourceProduct['grossCents'],'cancelCents'=>$sourceProduct['cancelCents'],'products'=>[$sourceProduct]]);
                    if($approved&&$customerView)$lineTurnover['salesTurnoverCents']=$sourceProduct['netCents'];
                    if($approved&&!$customerView){
                        $products[$key]+=['closingBreakdown'=>true,'panelCancellationCents'=>0];
                        if($entry['panelCancellationCents']>0)$products[$key]['panelCancellationCents']+=$sourceProduct['cancelCents'];
                    }
                    TurnoverAmounts::add($products[$key],$lineTurnover);
                    SourceSalesAmounts::add($products[$key],SourceSalesAmounts::order($provider,['grossCents'=>$sourceProduct['grossCents'],'cancelCents'=>$sourceProduct['cancelCents'],'products'=>[$sourceProduct]]));
                    foreach (['grossCents','cancelCents','returnCents','netCents'] as $field) $products[$key][$field]=SalesUnitTotals::add($products[$key][$field],$product[$field]);
                    foreach (['quantity','netQuantity'] as $field) $products[$key][$field]=$products[$key][$field]===null||$product[$field]===null?null:$products[$key][$field]+$product[$field];
                    if (!$products[$key]['imageUrl']) $products[$key]['imageUrl']=KoctasProductMapper::imageUrl($product['imageUrl']??null);
                }
            }
            if($map!==null)return [...$base,'available'=>true,
                'partialHistory'=>$coverageStart>$start||$separateCoverage||$unverifiedDays!==[],
                'asOf'=>$coverageEnd->format(DATE_ATOM)];
            $products=$summaryOnly?[]:(new SalesProductImages($this->db))->attach($company,$provider,array_values($products));
            $units=$customerView?'quantity':'netQuantity';
            $amount=$customerView?'salesTurnoverCents':'netCents';
            if($customerView)$products=array_values(array_filter($products,static fn(array $row):bool=>$row['quantity']!==0));
            usort($products,fn($a,$b)=>(($b[$units]??-1)<=>($a[$units]??-1))?:($b[$amount]<=>$a[$amount])?:strcmp($a['sku'].$a['title'],$b['sku'].$b['title']));
            $unknownQuantities=count(array_filter($products,fn($row)=>$row[$units]===null));
            $top=$missing?[]:array_slice(array_values(array_filter($products,fn($row)=>($row[$units]??0)>0)),0,10);
            if($direct&&!$onlyClosed){
                $totals=DirectOrderSales::period($totals+compact('from','to'),$state);
                unset($totals['from'],$totals['to']);
                $refundsVerified=$refundsVerified&&isset($totals['returnCents']);
                if(!$refundsVerified){
                    $totals['returnCents']=null;
                    foreach($days as &$value)$value['returnCents']=null;
                    unset($value);
                }
            }
            if(!$refundsVerified){
                $totals['returnedOrders']=null;
                foreach($days as &$value)$value['returnedOrders']=null;
                unset($value);
            }
            if($policyPeriod){
                $manual=$this->manualTotals??ManualSalesTotals::load($this->db,$company,$from,$to);
                $manual->apply($totals,$channel,$from,$to);
                $manual->applyDays($days,$channel,$from,$to,$customerView);
                SalesPolicy::decorate($totals,$customerView,$refundsVerified);
                foreach($days as &$daily)SalesPolicy::decorate($daily,$customerView,$refundsVerified);
                unset($daily);
                $base['salesPolicy']=true;
                if(!$customerView&&$unresolved>0)$base['unresolvedCancellationCents']=$unresolved;
            }
            $totals['netCents']=!isset($totals['grossCents'],$totals['cancelCents'],$totals['returnCents'])
                ?null:$totals['grossCents']-$totals['cancelCents']-$totals['returnCents'];
            return [...$base,'available'=>true,'panelBasis'=>['idefix'=>'before_discounts','pazarama'=>'buyer_payment'][$provider]??'invoice','refundsVerified'=>$refundsVerified,'totals'=>$totals,'products'=>array_slice($products,$page*$limit,$limit),'topProducts'=>$top,'productCount'=>count($products),'pageSize'=>$limit,'hasMore'=>count($products)>($page+1)*$limit,'days'=>$days,
                'missingProductOrders'=>$missing,'unknownQuantities'=>$unknownQuantities,'partialHistory'=>$coverageStart>$start||$separateCoverage||$unverifiedDays!==[],
                ...($unverifiedDays?['unverifiedDays'=>array_keys($unverifiedDays)]:[]),
                ...($separateCoverage?['coverageGap'=>['from'=>$archive['untilExclusive']->format(DATE_ATOM),'until'=>$liveStart->format(DATE_ATOM)]]:[]),
                'coverageStart'=>$useArchive||$onlyClosed?$coverageStart->format(DATE_ATOM):$state['startDate'],
                'coverageFrom'=>$coverageStart->setTimezone(new \DateTimeZone('Europe/Istanbul'))->format('Y-m-d'),
                'asOf'=>$useLive&&!$onlyClosed?$state['watermark']:$coverageEnd->format('Y-m-d\TH:i:s.uP')];
        };
        return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
    }

    private function salesState(int $company,string $provider):array
    {
        $sync=$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_'.$provider]);
        $state=$sync?json_decode($sync['payload'],true,32,JSON_THROW_ON_ERROR):[];
        $direct=DirectOrderSales::supports($provider);
        if($direct)$state=DirectOrderSales::state($this->db,$company,$provider);
        if($provider==='shopify')$state=ShopifySales::state($this->db,$company);
        if($provider==='hepsiburada')$state=HepsiburadaSalesOrders::reportingState($state);
        return $state;
    }

    /** Match against whole calendar months even for a one-day report. No buyer details leave the reader. */
    public function includedOrders(int $company,string $provider,string $firstMonth,string $lastMonth):\Generator
    {
        $zone=new \DateTimeZone('Europe/Istanbul');
        $start=new \DateTimeImmutable($firstMonth.'-01',$zone);
        $end=(new \DateTimeImmutable($lastMonth.'-01',$zone))->modify('last day of this month')->setTime(23,59,59,999999);
        $state=$this->salesState($company,$provider);
        $live=!empty($state['watermark'])&&!empty($state['startDate'])&&!isset($state['scanEnd']);
        $since=$live?new \DateTimeImmutable($state['startDate']):null;
        $archive=(!$live||$start<$since)?($this->archive??=new HistoricalSalesArchive($this->db))->snapshot($company,$provider,$start,$end):null;
        $limit=$archive['untilExclusive']??null;
        if($limit&&$since)$limit=min($since,$limit);
        if($live)$end=min($end,max(new \DateTimeImmutable($state['watermark']),$limit??$start));
        foreach($this->reportOrders($company,$provider,$since,$archive['orders']??[],$limit,$start,$end) as $entry){
            $order=$entry['source'];
            $time=new \DateTimeImmutable($order['createdAt']);
            if(empty($order['orders'])||$time<$start||$time>$end)continue;
            yield [substr(SalesCalendar::day($order['createdAt']),0,7),
                $order['orderNumber']??$order['externalId']??null,TurnoverAmounts::order($provider,$order)['turnoverCents']];
        }
    }

    private function reportOrders(int $company,string $provider,?\DateTimeImmutable $liveStart,array $archive,?\DateTimeImmutable $archiveLimit,\DateTimeImmutable $start,\DateTimeImmutable $end): \Generator
    {
        foreach ($archive as $source) {
            if (new \DateTimeImmutable($source['createdAt']) < $archiveLimit) yield ['source'=>$source,'order'=>$source];
        }
        if ($liveStart === null) return;

        if(DirectOrderSales::supports($provider))$rows=DirectOrderSales::rows($this->db,$company,$provider,$start->modify('-1 day')->format('Y-m-d'),$end->modify('+1 day')->format('Y-m-d'));
        elseif(!in_array($provider,['pttavm','trendyol','shopify'],true))$rows=$provider==='hepsiburada'?(new HepsiburadaSalesOrders($this->db))->rows($company):$this->db->run('SELECT payload FROM records WHERE company_id=? AND kind=? ORDER BY id',[$company,'order_'.$provider]);
        if(in_array($provider,['pttavm','trendyol'],true))$rows=$this->db->run('SELECT payload FROM recent_orders WHERE company_id=? AND provider=? ORDER BY id',[$company,$provider]);
        if($provider==='shopify')$rows=ShopifySales::rows($this->db,$company,$liveStart->modify('-1 day')->format('Y-m-d'),'9999-12-31');
        foreach (($this->projection??=new UndeliveredSalesReader($this->db))->orders($company,$provider,$rows) as $entry) {
            if (new \DateTimeImmutable($entry['order']['createdAt']) >= $liveStart) yield $entry;
        }
    }
}

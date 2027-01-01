<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads completed local order snapshots, without API calls or customer details. */
final class MarketplaceSalesSummary
{
    public const PROVIDERS=['Koçtaş'=>'koctas','n11'=>'n11','Pazarama'=>'pazarama','idefix'=>'idefix','Hepsiburada'=>'hepsiburada','PTT AVM'=>'pttavm','Trendyol'=>'trendyol','Shopify'=>'shopify'];
    // Order-only feeds extend reporting without becoming invoice or notification sources.
    public const REPORT_PROVIDERS=self::PROVIDERS+DirectOrderSales::PROVIDERS;
    public function __construct(private Database $db,private ?UndeliveredSalesReader $projection=null,private ?HistoricalSalesArchive $archive=null,private ?string $closingDirectory=null){}
    public function dashboard(int $company,array $channels,string $month,?\DateTimeImmutable $clock=null,?array $range=null,bool $includePeriodMetrics=false,bool $customerView=false,bool $homeMonth=false,bool $shopify=false,?bool &$closedPeriod=null): array
    {
        $zone=new \DateTimeZone('Europe/Istanbul');$clock=($clock??new \DateTimeImmutable('now',$zone))->setTimezone($zone);
        $monthStart=new \DateTimeImmutable($month.'-01 00:00:00',$zone);$monthEnd=min($clock,$monthStart->modify('last day of this month')->setTime(23,59,59));
        if($range!==null){[$monthStart,$requestedEnd]=ReportPeriod::range($range['from'],$range['to'],!empty($range['history']));$monthEnd=min($clock,$requestedEnd);}
        $oldest=$clock->setTime(0,0)->modify('-60 days');$items=[];
        $windows=SalesPeriodMetrics::windows($clock);
        if(!$includePeriodMetrics)$windows=['month'=>$windows['month']];
        $metrics=array_fill_keys(array_column($channels,'name'),[]);
        if($includePeriodMetrics)$oldest=min($oldest,...array_column($windows,0));
        $archiveStart=min($monthStart,...array_column($windows,0));
        $earliest=min($archiveStart,$oldest->modify('-4 days'));
        // Connection health reads only feed snapshots. Closing allocations are financial views.
        $closing=$shopify||(!$includePeriodMetrics&&!$customerView)?null:ClosingSales::open($this->db,$company,$earliest,$clock,$customerView,$this->closingDirectory);
        $salesView=$includePeriodMetrics||$customerView;
        $policyPeriod=$salesView&&$monthStart->format('Y-m-d')>=SalesPolicy::START;
        $closedPeriod=$policyPeriod||($closing?->overlaps($monthStart->format('Y-m-d'),$monthEnd->format('Y-m-d'))??false);
        $web=$includePeriodMetrics&&!$customerView?$closing?->webEntry():null;
        if($web&&!in_array(ClosingSales::WEB,array_column($channels,'name'),true))$channels[]=['name'=>ClosingSales::WEB];
        $coverage=$closing?ClosingDashboard::archive($zone):null;
        $read=function()use($company,$channels,$clock,$month,$monthStart,$monthEnd,$archiveStart,$oldest,$zone,$range,$windows,$customerView,$homeMonth,$closing,$coverage,$web,$salesView,&$metrics,&$items){
            $manual=$salesView?ManualSalesTotals::load($this->db,$company,min($oldest->modify('-4 days'),$archiveStart)->format('Y-m-d'),$clock->format('Y-m-d')):null;
            foreach($channels as $channel){
                $isWeb=$web!==null&&$channel['name']===ClosingSales::WEB;
                $statement=$closing?->includes($channel['name'])?$closing:null;
                $provider=self::REPORT_PROVIDERS[$channel['name']]??null;$base=['channel'=>$channel['name'],'available'=>false,'message'=>'Günlük satış aktarımı bekleniyor.'];
                if($isWeb)$provider='vizyona_web';
                if(!$provider){$items[]=$base;continue;}
                $row=$isWeb?null:$this->db->one('SELECT payload FROM records WHERE company_id=? AND kind=?',[$company,'sync_'.$provider]);$state=$row?json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR):[];
                $direct=DirectOrderSales::supports($provider);
                if($direct)$state=DirectOrderSales::state($this->db,$company,$provider);
                if($provider==='shopify')$state=ShopifySales::state($this->db,$company);
                if($provider==='hepsiburada')$state=HepsiburadaSalesOrders::reportingState($state);
                $ready=!empty($state['watermark'])&&!empty($state['startDate'])&&($provider!=='idefix'||!empty($state['ordersPublished']));
                $liveStart=$ready?(new \DateTimeImmutable($state['startDate']))->setTimezone($zone):null;
                $watermark=$ready?(new \DateTimeImmutable($state['watermark']))->setTimezone($zone):null;
                $live=$ready&&!isset($state['scanEnd']);
                $history=null;
                if(!$isWeb&&(!$live||$archiveStart<$liveStart)){
                    $history=($this->archive??=new HistoricalSalesArchive($this->db))->snapshot($company,$provider,$archiveStart,$clock);
                    if($live&&$history&&$history['from']>=$liveStart)$history=null;
                }
                if(!$live){
                    if($ready&&$provider==='koctas'){
                        $completed=(new KoctasCompletedPeriodMetrics($this->db))->read($company,$windows,$liveStart,$watermark,$clock);
                        foreach($completed as $key=>$snapshot){
                            if(!$salesView||$windows[$key][0]->format('Y-m-d')<SalesPolicy::START)continue;
                            // Aggregates cannot prove who cancelled. Prefer the order archive or wait for the scan.
                            if($snapshot['cancelledTurnoverCents']>0||$snapshot['returnCents']>0){
                                unset($completed[$key]);
                                continue;
                            }
                            $snapshot['salesOrders']=$snapshot['orders'];
                            if($manual&&$manual->amount($channel['name'],$windows[$key][0]->format('Y-m-d'),$windows[$key][1]->format('Y-m-d'))>0){
                                unset($completed[$key]);
                                continue;
                            }
                            if($customerView)$snapshot['salesTurnoverCents']-=$snapshot['returnCents'];
                            SalesPolicy::decorate($snapshot,$customerView);
                            $completed[$key]=$snapshot;
                        }
                        $metrics[$channel['name']]=$completed;
                    }
                    if($statement&&!$history)$history=$coverage;
                    if(!$history){
                        if($ready)$base['message']='Satış aktarımı tamamlanıyor.';
                        $items[]=$base;
                        continue;
                    }
                }
                if($direct)$state=DirectOrderSales::includeVerifiedHistory($state,$history);
                $from=$history['from']??$liveStart;
                $through=min($clock,$live?$watermark:$history['untilExclusive']->modify('-1 microsecond'));
                $sourceFrom=$from;
                $sourceThrough=$through;
                if($statement){
                    $from=min($from,$coverage['from']);
                    $through=min($clock,max($through,$coverage['untilExclusive']->modify('-1 microsecond')));
                }
                $archiveEnd=$history?($live?min($history['untilExclusive'],$liveStart):$history['untilExclusive']):null;
                $gap=$history&&$live&&$archiveEnd<$liveStart;
                $unknown=[];
                foreach($history['unverifiedOrderTimes']??[] as $at){
                    $instant=new \DateTimeImmutable($at);
                    if($instant>=$from&&$instant<$archiveEnd&&$instant<=$through)$unknown[SalesCalendar::day($at)]=true;
                }
                $incomplete=static function(\DateTimeImmutable $start,\DateTimeImmutable $end)use($unknown,$gap,$archiveEnd,$liveStart,$statement):bool{
                    if($statement&&ClosingDashboard::covers($statement,$start,$end))return false;
                    if($gap&&$start<$liveStart&&$end>=$archiveEnd)return true;
                    $first=$start->format('Y-m-d');$last=$end->format('Y-m-d');
                    foreach($unknown as $day=>$_)if($day>=$first&&$day<=$last)return true;
                    return false;
                };
                $verified=static fn(\DateTimeImmutable $start,\DateTimeImmutable $end):bool=>($statement&&ClosingDashboard::covers($statement,$start,$end))||($direct
                    ? !$incomplete($start,$end)&&DirectOrderSales::refundsVerified($state,$start->format('Y-m-d'),$end->format('Y-m-d'))
                    : (!$live||$end<$liveStart||$provider!=='idefix'||($state['refundsVerified']??false)===true)
                    &&(!$history||$start>=$archiveEnd||$end<$from||($history['refundsVerified']??false)===true));
                $rows=[];
                if($live){
                    $historyStart=$provider==='n11'?$oldest->modify('-4 days'):$oldest;
                    $date=$this->db->mysql()?"SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt')),1,10)":"SUBSTR(JSON_EXTRACT(payload,'$.createdAt'),1,10)";
                    if($direct)$rows=DirectOrderSales::rows($this->db,$company,$provider,min($historyStart,$monthStart)->modify('-1 day')->format('Y-m-d'),$clock->modify('+1 day')->format('Y-m-d'));
                    elseif(!in_array($provider,['pttavm','trendyol','shopify'],true))$rows=$provider==='hepsiburada'?(new HepsiburadaSalesOrders($this->db))->rows($company):$this->db->run("SELECT payload FROM records WHERE company_id=? AND kind=? AND (($date BETWEEN ? AND ?) OR ($date BETWEEN ? AND ?))",[$company,'order_'.$provider,$historyStart->modify('-1 day')->format('Y-m-d'),$clock->modify('+1 day')->format('Y-m-d'),$monthStart->modify('-1 day')->format('Y-m-d'),$monthEnd->modify('+1 day')->format('Y-m-d')]);
                    if(in_array($provider,['pttavm','trendyol'],true))$rows=$this->db->run("SELECT payload FROM recent_orders WHERE company_id=? AND provider=? AND (($date BETWEEN ? AND ?) OR ($date BETWEEN ? AND ?))",[$company,$provider,$historyStart->modify('-1 day')->format('Y-m-d'),$clock->modify('+1 day')->format('Y-m-d'),$monthStart->modify('-1 day')->format('Y-m-d'),$monthEnd->modify('+1 day')->format('Y-m-d')]);
                    if($provider==='shopify')$rows=ShopifySales::rows($this->db,$company,min($historyStart,$monthStart)->modify('-1 day')->format('Y-m-d'),$clock->modify('+1 day')->format('Y-m-d'));
                }
                $orders=[];
                $entries=$isWeb?[$web]:$this->entries($company,$provider,$rows,$history,$live?$liveStart:null);
                if($statement)$entries=$statement->entries($channel['name'],$entries);
                $policy=$salesView?new SalesPolicy($this->db,$company,$provider,$customerView):null;
                foreach($entries as $entry){
                    if($provider==='amazontr'&&empty($entry['closedSale']))$entry=DirectOrderSales::refundEntry($state,$entry);
                    if($policy)$entry=$policy->apply($entry);
                    $closed=($entry['closedSale']??false)===true;
                    $order=$entry['order'];if(($order['orders']??0)<=0)continue;
                    $quantity=isset($order['products'])?0:null;
                    foreach($order['products']??[] as $product)$quantity=$quantity===null||($product['netQuantity']??null)===null?null:$quantity+$product['netQuantity'];
                    $salesQuantity=isset($order['products'])?0:null;
                    foreach($order['products']??[] as $p){
                        $count=$direct?SalesUnitTotals::activeLine($p):(isset($p['cancelledQuantity'])?($p['quantity']===null?null:$p['quantity']-$p['cancelledQuantity']):($p['cancelCents']===0?$p['quantity']:($p['cancelCents']===$p['grossCents']?0:($p['returnCents']===0?$p['netQuantity']:null))));
                        $salesQuantity=$salesQuantity===null||$count===null?null:$salesQuantity+$count;
                    }
                    $orderedQuantity=SalesUnitTotals::quantity($entry['source'],'quantity');
                    if($customerView)$salesQuantity=SalesUnitTotals::activeOrder($entry['source']);
                    $turnover=TurnoverAmounts::order($closed?'':$provider,$entry['source']);
                    $salesOrders=$entry['salesOrders']??TurnoverAmounts::activeOrders($entry['source']);
                    if($closed&&$customerView){
                        $salesQuantity=$quantity;
                        $turnover['salesTurnoverCents']=isset($order['grossCents'],$order['cancelCents'],$order['returnCents'])
                            ?$order['grossCents']-$order['cancelCents']-$order['returnCents']:null;
                    }
                    if(!$customerView&&($entry['closingBreakdown']??false)===true){
                        $turnover['closingBreakdown']=true;
                        $turnover['panelCancellationCents']=$entry['panelCancellationCents'];
                    }
                    if($provider==='amazontr'&&($entry['source']['amazonRemainingCents']??null)===0
                        &&($entry['source']['state']??null)==='CANCELED'&&$turnover['turnoverCents']===null){
                        $turnover['salesTurnoverCents']=0;
                    }
                    $orders[]=['at'=>new \DateTimeImmutable($order['createdAt']),'quantity'=>$quantity,'salesQuantity'=>$salesQuantity,
                        'orderedQuantity'=>$orderedQuantity,
                        'salesOrders'=>$salesOrders,'operationalCancelCents'=>$order['operationalCancelCents']??0,...SourceSalesAmounts::order($provider,$entry['source']),...$turnover,...TurnoverAmounts::orderCounts($entry['source']),...array_intersect_key($order,SalesCalendar::ZERO)];
                }
                $periods=[];foreach(['today'=>1,'seven'=>7,'thirty'=>30] as $key=>$days)$periods[$key]=SalesSummaryPeriods::rolling($orders,$days,$clock,$from,$through);
                if($provider==='hepsiburada')foreach(['seven'=>7,'thirty'=>30] as $key=>$days)$periods[$key]=SalesSummaryPeriods::completed($orders,$days,$clock,$from,$through);
                if($provider==='n11')foreach(['seven','thirty'] as $key)$periods[$key]=N11SummaryPeriods::window($orders,$key,$clock,$from,$through);
                $selected=$statement?->overlaps($monthStart->format('Y-m-d'),$monthEnd->format('Y-m-d'));
                $periods['month']=SalesSummaryPeriods::window($orders,$monthStart,$monthEnd,$selected?$from:$sourceFrom,$selected?$through:$sourceThrough);
                if($gap||$unknown){
                    $affected=static fn(array $p):bool=>$incomplete(new \DateTimeImmutable($p['from'],$zone),new \DateTimeImmutable($p['to'].' 23:59:59',$zone));
                    foreach($periods as $key=>$period){
                        if($affected($period))$periods[$key]['partial']=true;
                        if(isset($period['previous'])&&($periods[$key]['partial']||$affected($period['previous'])))$periods[$key]['previous']=null;
                    }
                }
                if($direct||$statement)foreach($periods as $key=>$period){
                    $periods[$key]=ClosingDashboard::period($period,$statement,$customerView,$direct,$state);
                }
                if($salesView){
                    foreach($periods as &$period){
                        $manual?->applyPeriod($period,$channel['name']);
                        SalesSummaryPeriods::decoratePolicy($period,$customerView,$verified,$zone);
                    }
                    unset($period);
                }
                $chartEnd=$provider==='hepsiburada'?$clock->setTime(0,0)->modify('-1 second'):$clock;
                $chartStart=$chartEnd->setTime(0,0)->modify('-29 days');$chartLabel='Son 30 gün';
                if($provider==='n11'){$chartStart=new \DateTimeImmutable($periods['thirty']['from'].' 00:00:00',$zone);$chartLabel='Son 1 aylık satış';}
                if($range!==null||$month!==$clock->format('Y-m')){$chartStart=$monthStart;$chartEnd=$monthEnd;$chartLabel=$range!==null?'Seçili tarih aralığı':'Seçili ay';}
                $chart=[];for($day=$chartStart;$day<=$chartEnd;$day=$day->modify('+1 day')){
                    $closedDay=$statement&&$day->format('Y-m')===ClosingSales::MONTH;
                    $value=SalesSummaryPeriods::window($orders,$day,min($clock,$day->setTime(23,59,59)),$closedDay?$from:$sourceFrom,$closedDay?$through:$sourceThrough);
                    $known=(!$direct||$value['orders']>0||DirectOrderSales::verified($state,$value['from'],$value['to']))&&$value['available']&&!$value['partial']&&!isset($unknown[$day->format('Y-m-d')])
                        &&!($gap&&$day->setTime(23,59,59)>=$archiveEnd&&$day<$liveStart);$entry=['date'=>$day->format('Y-m-d')];
                    if($closedDay){
                        $known=true;
                        if(!$customerView){
                            $entry['closingBreakdown']=true;
                            $entry['panelCancellationCents']=$value['panelCancellationCents']??0;
                        }
                    }
                    foreach([...array_keys(TurnoverAmounts::ZERO),'amountCents','salesCents','panelSalesCents','platformDiscountCents','sellerDiscountCents','grossCents','cancelCents','returnCents','quantity','salesQuantity','orderedQuantity'] as $key)$entry[$key]=$known?$value[$key]:null;
                    if($direct&&!$closedDay&&!DirectOrderSales::refundsVerified($state,$value['from'],$value['to']))$entry['amountCents']=$entry['returnCents']=null;
                    if($salesView&&$entry['date']>=SalesPolicy::START){
                        if($known)$manual?->apply($entry,$channel['name'],$entry['date'],$entry['date']);
                        elseif(!$customerView)$entry['panelCancellationCents']=null;
                        SalesPolicy::decorate($entry,$customerView,$known&&$verified($day,$day));
                    }
                    $chart[]=$entry;
                }
                $refundsVerified=$verified($monthStart,$monthEnd)&&(!$direct||isset($periods['month']['returnCents']));
                foreach($windows as $key=>[$start,$end]){
                    if($isWeb&&($orders[0]['at']<$start||$orders[0]['at']>$end))continue;
                    if(!$statement||!ClosingDashboard::covers($statement,$start,$end)){
                        if(isset($metrics[$channel['name']][$key]))continue;
                        if($gap&&$start>=$archiveEnd&&$end<$liveStart)continue;
                    }
                    $overlap=$statement?->overlaps($start->format('Y-m-d'),$end->format('Y-m-d'));
                    $window=SalesPeriodMetrics::marketplace($orders,[$key=>[$start,$end]],$overlap?$from:$sourceFrom,$overlap?$through:$sourceThrough,$verified($start,$end),$customerView,$direct,$state,$statement,$salesView);
                    if(!isset($window[$key]))continue;
                    if($manual&&$start->format('Y-m-d')>=SalesPolicy::START){
                        $manual->apply($window[$key],$channel['name'],$start->format('Y-m-d'),$end->format('Y-m-d'));
                        SalesPolicy::decorate($window[$key],$customerView,$verified($start,$end));
                    }
                    if($incomplete($start,$end))$window[$key]['partial']=true;
                    $metrics[$channel['name']][$key]=$window[$key];
                }
                // An archive read solely for the comparison must not activate the selected period.
                if($isWeb&&($orders[0]['at']<$monthStart||$orders[0]['at']>$monthEnd))continue;
                if(!$live&&($monthStart>=$archiveEnd||$monthEnd<$sourceFrom)&&!$selected){
                    if($ready)$base['message']='Satış aktarımı tamamlanıyor.';
                    $items[]=$base;
                    continue;
                }
                if($homeMonth){
                    // Reuse the Istanbul calendar snapshot, independent of the selected reporting period.
                    $current=$metrics[$channel['name']]['month']??null;
                    $periods['homeMonth']=[
                        'available'=>$current!==null,'partial'=>!empty($current['partial']),
                        'salesOrders'=>$current['salesOrders']??null,'salesTurnoverCents'=>$current['salesTurnoverCents']??null,
                    ];
                    if($salesView&&$windows['month'][0]->format('Y-m-d')>=SalesPolicy::START){
                        $periods['homeMonth']['salesOrders']=$current['orders']??null;
                        $periods['homeMonth']['salesTurnoverCents']=$current['policyRevenueCents']??null;
                    }
                }
                if(!$selected){$from=$sourceFrom;$through=$sourceThrough;}
                // PTT return/net figures come from validated order statuses, not bank repayment confirmation.
                $items[]=['channel'=>$channel['name'],'selectedRange'=>$range,'available'=>true,'displayBasis'=>'sales_before_returns','panelBasis'=>['idefix'=>'before_discounts','pazarama'=>'buyer_payment'][$provider]??'invoice','periodPolicy'=>$provider==='n11'?'n11_inclusive':null,'completedPeriods'=>$provider==='hepsiburada','chartLabel'=>$chartLabel,'refundsVerified'=>$refundsVerified,'periods'=>$periods,'days'=>$chart,'coverageFrom'=>$from->format('Y-m-d'),'asOf'=>$through->format(DATE_ATOM)];
            }
        };
        $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
        $summary=SalesPeriodMetrics::summarize($windows,$metrics,$includePeriodMetrics,$web?[ClosingSales::WEB]:[],$salesView,$customerView);
        return ['date'=>$clock->format('Y-m-d'),'channels'=>$items,...($includePeriodMetrics
            ?['periodMetrics'=>$summary]
            :['currentMonthTurnoverCents'=>$summary['all']['month'][$customerView&&$windows['month'][0]->format('Y-m-d')>=SalesPolicy::START?'policyRevenueCents':'turnoverCents']])];
    }
    /** Financial archives stop at the first live instant, even if the source windows overlap. */
    private function entries(int $company,string $provider,iterable $rows,?array $history,?\DateTimeImmutable $liveStart): \Generator
    {
        if($history){
            $limit=$liveStart?min($liveStart,$history['untilExclusive']):$history['untilExclusive'];
            foreach($history['orders'] as $order){
                $at=new \DateTimeImmutable($order['createdAt']);
                if($at>=$history['from']&&$at<$limit)yield ['source'=>$order,'order'=>$order];
            }
        }
        if(!$liveStart)return;
        foreach(($this->projection??=new UndeliveredSalesReader($this->db))->orders($company,$provider,$rows) as $entry){
            if(!$history||new \DateTimeImmutable($entry['order']['createdAt'])>=$liveStart)yield $entry;
        }
    }

    public static function idefixSale(array $summary,string $month,string $channel='idefix'): ?array
    {
        foreach($summary['channels'] as $item)if($item['channel']===$channel&&!empty($item['periods']['month']['available'])){
            $value=$item['periods']['month'];
            $verified=($item['refundsVerified']??false)===true;
            return ['channel'=>$channel,'month'=>$month,...array_intersect_key($value,SalesCalendar::ZERO),'integration'=>self::REPORT_PROVIDERS[$channel],'refundsVerified'=>$verified,'source'=>(isset(DirectOrderSales::PROVIDERS[$channel])||in_array($channel,['Shopify','Trendyol'],true))?$channel.' sipariş aktarımı':($channel==='PTT AVM'?'PTT AVM sipariş aktarımı · İndirimler, iptaller ve sipariş durumuyla doğrulanan iadeler düşülür.':($verified?'idefix sipariş ve onaylı iade aktarımı':'idefix sipariş aktarımı · İptaller düşülür; iadeler henüz aktarılmadı.')),'updated'=>$item['asOf']];
        }
        return null;
    }
}

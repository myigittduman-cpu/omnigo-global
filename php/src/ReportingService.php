<?php
declare(strict_types=1);
namespace Omnigo;

/** One consistent local snapshot. Missing coverage remains null, never a fabricated zero. */
final class ReportingService
{
    public function __construct(private Database $db,private ?HistoricalSalesArchive $archive=null) {}
    public function report(array $user,int $company,string $from,string $to,string $channel='all',?\DateTimeImmutable $clock=null,bool $allowPartial=false): array
    {
        $zone=new \DateTimeZone('Europe/Istanbul');$clock=($clock??new \DateTimeImmutable('now',$zone))->setTimezone($zone);
        $today=$clock->format('Y-m-d');
        if($to>$today)Http::fail(400,'Satış raporunun bitiş tarihi bugünden sonra olamaz.');
        $historyPreset=ReportPeriod::isHistory($from,$to,$this->db,$company,$user,$channel,$today,$this->archive);
        [$start,$end]=ReportPeriod::range($from,$to,$historyPreset);
        [$previousFrom,$previousTo]=ReportPeriod::previous($from,$to,$historyPreset);
        $longRange=$start->diff($end)->days>365;
        return $this->db->transaction(function()use($user,$company,$from,$to,$channel,$start,$end,$clock,$zone,$previousFrom,$previousTo,$historyPreset,$longRange,$allowPartial) {
            $companyRow=PortalCompanies::find($this->db,$company)??Http::fail(404,'Mağaza bulunamadı.');
            $protected=$user['role']==='client'&&(new CustomerPermissions($this->db,$company))->protectsLifecycle($user,$to);
            $markets=array_values(array_filter(CustomerMarketplaces::pageChannels($this->db,$company,$user,$channel),fn($c)=>MarketplaceVisibility::visible($c['name'])&&($user['role']==='admin'||$c['status']==='active'||!empty($c['historical']))&&($channel==='all'||$c['name']===$channel)));
            if($channel!=='all'&&!$markets)Http::fail(404,'Pazaryeri bulunamadı.');
            $admin=$user['role']==='admin';
            $unified=$from>=SalesPolicy::START&&$channel==='all';
            if($unified)$markets=array_map(static fn(string $name):array=>['name'=>$name],PolicySalesSnapshot::channels($this->db,$company,$user,$from,$to));
            $incomplete=false;
            $webCutoff=null;
            $isolated=0;
            // A statement-only web entry belongs to exactly one of the two non-overlapping periods.
            if($admin&&$channel==='all'&&!in_array(ClosingSales::WEB,array_column($markets,'name'),true)){
                if(ClosingSales::open($this->db,$company,$start,min($end,$clock),false)?->webEntry()!==null){
                    $markets[]=['name'=>ClosingSales::WEB,'statementOnly'=>true];
                }elseif(!$longRange){
                    $priorStart=new \DateTimeImmutable($previousFrom,$zone);
                    $priorEnd=new \DateTimeImmutable($previousTo.' '.min($end,$clock)->format('H:i:s'),$zone);
                    if(ClosingSales::open($this->db,$company,$priorStart,$priorEnd,false)?->webEntry()!==null)$webCutoff=$priorEnd;
                }
            }
            $series=[];$products=[];$notes=[];$current=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,'salesOrders'=>0,'orderedUnits'=>0,'soldUnits'=>0];$previous=$current;$available=0;$comparable=0;$refundsVerified=true;
            $manual=$to>=SalesPolicy::START?ManualSalesTotals::load($this->db,$company,$previousFrom,$to):null;
            $analytics=new SalesAnalytics($this->db,archive:$this->archive,manualTotals:$manual);
            $selected=$unified?new SalesAnalytics($this->db,new UndeliveredSalesReader($this->db,companies:[]),$this->archive,manualTotals:$manual):$analytics;
            $web=$unified?PolicySalesSnapshot::web($this->db,$company,$start,min($end,$clock),$manual,!$admin):[];
            foreach($web as $name=>$result)$markets[]=['name'=>$name,'web'=>true];
            $priorWeb=null;
            foreach($markets as $market) {
                try{
                    $report=$web[$market['name']]??$selected->report($user,$company,$market['name'],$from,$to,0,5000,$clock,$historyPreset);
                }catch(HttpError $error){
                    if(!$unified||$error->getCode()!==404)throw $error;
                    $report=['available'=>false,'hasMore'=>false,'message'=>'Kanal verileri doğrulanamadı.'];
                }
                if($unified&&!PolicySalesSnapshot::covered($report,$to))$incomplete=true;
                if($report['hasMore'])Http::fail(422,'Rapor 5.000 ürünü aşıyor. Daha kısa bir tarih aralığı seçin.');
                if(!$admin)unset($report['totals']['closingBreakdown'],$report['totals']['panelCancellationCents']);
                $item=['channel'=>$market['name'],'panelBasis'=>$report['panelBasis']??'invoice','available'=>$report['available'],'refundsVerified'=>$report['refundsVerified']??null,'message'=>$report['message']??'','days'=>[],'asOf'=>$report['asOf']??null,'totals'=>$report['totals']??null,'comparable'=>false];
                if($report['available']) {
                    if(($report['refundsVerified']??true)===false){$refundsVerified=false;$notes[]=$market['name'].': iptaller düşülmüştür, iadeler henüz aktarılmadı. Tutar kesin net satış değildir.';}
                    ++$available;
                    self::addTotals($current,$report['totals'],$admin);
                    if($admin&&($report['totals']['closingBreakdown']??false)===true){
                        $item['closingBreakdown']=true;
                        $item['panelCancellationCents']=$report['totals']['panelCancellationCents']??null;
                    }
                    $coverageStart=new \DateTimeImmutable($report['coverageStart']);$asOf=(new \DateTimeImmutable($report['asOf']))->setTimezone($zone);
                    $effectiveEnd=min($end,$clock,$asOf);
                    $full=!$report['partialHistory']&&$coverageStart<=$start&&$asOf->format('Y-m-d')>=$to;
                    $gapStart=isset($report['coverageGap'])?new \DateTimeImmutable($report['coverageGap']['from']):null;
                    $gapEnd=isset($report['coverageGap'])?new \DateTimeImmutable($report['coverageGap']['until']):null;
                    $unverifiedDays=array_fill_keys($report['unverifiedDays']??[],true);
                    $priorCutoff=new \DateTimeImmutable($previousTo.' '.$effectiveEnd->format('H:i:s'),$zone);
                    $prior=null;
                    if($full&&!$longRange&&empty($market['statementOnly'])){
                        if(!empty($market['web'])){
                            if($previousFrom>=SalesPolicy::START){
                                $priorWeb??=PolicySalesSnapshot::web($this->db,$company,new \DateTimeImmutable($previousFrom,$zone),$priorCutoff,$manual,!$admin);
                                $prior=$priorWeb[$market['name']]??null;
                            }else{
                                ++$isolated;
                            }
                        }else{
                            $reader=$previousFrom>=SalesPolicy::START?$selected:$analytics;
                            $prior=$reader->report($user,$company,$market['name'],$previousFrom,$previousTo,0,1,$priorCutoff);
                        }
                    }
                    if($prior&&$prior['available']&&!$prior['partialHistory']&&new \DateTimeImmutable($prior['asOf'])>=$priorCutoff) {
                        $item['comparable']=true;++$comparable;
                        self::addTotals($previous,$prior['totals'],$admin);
                    }elseif(!empty($market['statementOnly'])&&$full&&!$longRange){
                        // The isolated entry adds no recurring channel to the comparison.
                        ++$isolated;
                    }
                    $orderOnly=isset(DirectOrderSales::PROVIDERS[$market['name']]);
                    for($day=$start;$day->format('Y-m-d')<=$to;$day=$day->modify('+1 day')) {
                        $key=$day->format('Y-m-d');$known=$coverageStart<=$day&&$asOf>=$day
                            &&($gapStart===null||$day<$gapStart||$day>=$gapEnd);
                        $unverified=isset($unverifiedDays[$key]);
                        // Verified orders still contribute on a day the source covers only in part.
                        $verified=$report['days'][$key]??null;
                        $value=$verified??($known&&!$unverified&&(!$orderOnly||($unified&&$full))?[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS]:null);
                        $limited=$unverified||(!$known&&$verified!==null);
                        $item['days'][]=['date'=>$key,'turnoverCents'=>$value['turnoverCents']??null,'cancelledTurnoverCents'=>$value['cancelledTurnoverCents']??null,'salesTurnoverCents'=>$value['salesTurnoverCents']??null,'panelSalesCents'=>$value['panelSalesCents']??null,'grossCents'=>$value['grossCents']??null,'cancelCents'=>$value['cancelCents']??null,'returnCents'=>($report['refundsVerified']??true)?($value['returnCents']??null):null,'netCents'=>$value===null||in_array(null,[$value['grossCents'],$value['cancelCents'],$value['returnCents']],true)?null:$value['grossCents']-$value['cancelCents']-$value['returnCents'],'orders'=>$value['orders']??null,'partial'=>$value!==null&&($limited||$asOf<$day->setTime(23,59,59))];
                        $lastDay=array_key_last($item['days']);
                        if($admin&&($value['closingBreakdown']??false)===true){
                            $item['days'][$lastDay]['closingBreakdown']=true;
                            $item['days'][$lastDay]['panelCancellationCents']=$value['panelCancellationCents']??null;
                        }
                        $item['days'][$lastDay]['salesOrders']=$value['salesOrders']??$value['orders']??null;
                        $item['days'][$lastDay]['cancelledOrders']=$value['cancelledOrders']??null;
                        $item['days'][$lastDay]['returnedOrders']=$report['refundsVerified']?($value['returnedOrders']??null):null;
                        if($from>=SalesPolicy::START)SalesPolicy::decorate($item['days'][$lastDay],!$admin,$report['refundsVerified']);
                        if($limited)$item['days'][array_key_last($item['days'])]['coverageLimited']=true;
                    }
                    foreach($report['products'] as $p){
                        if(!$admin)unset($p['closingBreakdown'],$p['panelCancellationCents']);
                        $products[]=['channel'=>$market['name'],'panelBasis'=>$report['panelBasis']??'invoice','refundsVerified'=>$report['refundsVerified']??true,...$p];
                    }
                    if(!$full)$notes[]=$market['name'].': seçilen dönemin tamamı henüz aktarılmadı.';
                    if($report['missingProductOrders'])$notes[]=$market['name'].': bazı siparişlerin ürün ayrıntıları eksik.';
                    if($report['unknownQuantities'])$notes[]=$market['name'].($protected?': bazı ürünlerin satış adedi teyit edilemiyor.':': bazı ürünlerin net adedi teyit edilemiyor.');
                }
                $series[]=$item;
            }
            if(count($products)>5000)Http::fail(422,'Rapor çok fazla ürün içeriyor. Pazaryeri veya tarih aralığını daraltın.');
            $total=function(array $r):array{$r['netCents']=in_array(null,[$r['grossCents'],$r['cancelCents'],$r['returnCents']],true)?null:$r['grossCents']-$r['cancelCents']-$r['returnCents'];$r['salesTurnoverAverageCents']=$r['orders']&&$r['salesTurnoverCents']!==null?(int)round($r['salesTurnoverCents']/$r['orders']):null;$r['turnoverAverageCents']=$r['orders']&&$r['turnoverCents']!==null?(int)round($r['turnoverCents']/$r['orders']):null;$r['averageCents']=$r['orders']&&$r['netCents']!==null? (int)round($r['netCents']/$r['orders']):null;return $r;};
            $comparison=$comparable>0&&$available===$comparable+$isolated;
            if($unified&&!$allowPartial&&($incomplete||!$markets))$comparison=false;
            if($comparison&&$webCutoff!==null){
                $prior=$analytics->report($user,$company,ClosingSales::WEB,$previousFrom,$previousTo,0,1,$webCutoff);
                if(!$prior['available']||$prior['partialHistory']||new \DateTimeImmutable($prior['asOf'])<$webCutoff)$comparison=false;
                else self::addTotals($previous,$prior['totals'],true);
            }
            if($from>=SalesPolicy::START)SalesPolicy::decorate($current,!$admin,$refundsVerified);
            if($comparison&&$previousFrom>=SalesPolicy::START)SalesPolicy::decorate($previous,!$admin,isset($previous['returnCents']));
            if($unified&&$incomplete&&!$allowPartial){
                // Keep the documented invoice subtotal separate from an unverified store-wide turnover.
                foreach(['orders','salesOrders','turnoverCents','salesTurnoverCents','policyRevenueCents','policyGrossCents','policyAdjustmentCents'] as $key)$current[$key]=null;
            }
            $includePayments=$channel!=='Shopify'||$user['role']==='admin'||(new CustomerPermissions($this->db,$company))->allows($user,'payments');
            return ['company'=>[...$companyRow,...(new CustomerManagement($this->db))->profile($company,false)],'from'=>$from,'to'=>$to,'previousFrom'=>$previousFrom,'previousTo'=>$previousTo,
                ...(!empty($current['closingBreakdown'])?['closingBreakdown'=>true]:[]),
                ...($from>=SalesPolicy::START?['salesPolicy'=>true]:[]),
                ...($unified?['unifiedSales'=>true,'salesPartial'=>$incomplete||!$available||!isset($current['orders'],$current['policyRevenueCents'])]:[]),
                'refundsVerified'=>$refundsVerified,'generatedAt'=>$clock->format(DATE_ATOM),'channel'=>$channel,'availableChannels'=>$available,'selectedChannels'=>count($markets),'totals'=>$available?$total($current):null,
                'previousTotals'=>$comparison?$total($previous):null,'comparisonAvailable'=>$comparison,'series'=>$series,'products'=>$products,'notes'=>$notes,
                'payments'=>$includePayments?(new PaymentCalendar($this->db))->report($user,$company,$from,$to,$channel,historyPreset:$historyPreset):null];
        });
    }

    private static function addTotals(array &$total,array $row,bool $admin):void
    {
        SalesCalendar::add($total,$row);
        SourceSalesAmounts::add($total,$row);
        TurnoverAmounts::add($total,$row);
        $total['salesOrders']+=$row['salesOrders'];
        if($admin&&($row['closingBreakdown']??false)===true){
            $total['closingBreakdown']=true;
            $prior=array_key_exists('panelCancellationCents',$total)?$total['panelCancellationCents']:0;
            $total['panelCancellationCents']=isset($prior,$row['panelCancellationCents'])?$prior+$row['panelCancellationCents']:null;
        }
        foreach(['orderedUnits','soldUnits'] as $field)$total[$field]=SalesUnitTotals::add($total[$field],$row[$field]);
        foreach(array_keys(TurnoverAmounts::ORDER_COUNTS) as $field){
            $total[$field]=$total[$field]===null||($row[$field]??null)===null?null:$total[$field]+$row[$field];
        }
    }
}

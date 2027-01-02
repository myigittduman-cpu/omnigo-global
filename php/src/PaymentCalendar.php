<?php
declare(strict_types=1);
namespace Omnigo;

final class PaymentCalendar
{
    public function __construct(private Database $db) {}
    public function report(array $user,int $company,string $from,string $to,string $channel='all',bool $includeUpcoming=false,bool $captureForecast=false,bool $historyPreset=false,?string $periodStart=null): array
    {
        ReportPeriod::range($from,$to,$historyPreset);$repo=new Repository($this->db);
        MarketplaceVisibility::requireVisible($channel);
        $shopify=$channel==='Shopify';
        $channels=CustomerMarketplaces::pageChannels($this->db,$company,$user,$channel);
        $payments=ShopifyPageScope::rows($repo->records($company,'payments',$user),'channel',$shopify);
        $direct=$shopify?[]:ShopifyPageScope::rows(CustomerMarketplaces::directPayoutChannels($this->db,$company),'name',false);
        $channels=CustomerMarketplaces::payoutChannels([...$channels,...$direct],$payments);
        $allowed=array_column(array_filter($channels,fn($c)=>MarketplaceVisibility::visible($c['name'])&&($user['role']==='admin'||$c['status']==='active'||!empty($c['historical']))),'name');
        $admin = $user['role'] === 'admin';
        $forecast = $includeUpcoming && ($admin || (!empty($user['id'])
            && (new CustomerPermissions($this->db,$company))->allows($user,'payments')))
            ? (new UpcomingPaymentForecast($this->db))->read($company,$payments,$channels,$allowed,$channel,$admin,$captureForecast) : null;
        if(isset($forecast['manualChannels']))$forecast['manualChannels']=ShopifyPageScope::names($forecast['manualChannels'],$shopify);
        if(isset($forecast['recordChannels']))$forecast['recordChannels']=ShopifyPageScope::names($forecast['recordChannels'],$shopify);
        $payments=array_values(array_filter($payments,static fn(array $p):bool=>empty($p['integration'])
            &&empty($p['paymentStateUnknown'])&&empty($p['excludedFromTotals'])&&in_array($p['channel'],$allowed,true)));
        $periodView=$periodStart!==null&&$forecast!==null;
        if($forecast!==null){
            $dates=$settled=$pendingIds=[];
            foreach($payments as $payment){
                $day=$payment['status']==='paid'?$payment['paidDate']:$payment['expectedDate'];
                $amount=$payment['status']==='paid'?($payment['actualCents']??0):($payment['expectedCents']??0);
                if($periodView&&$day!==''&&$amount>0)$dates[]=$day;
                if(in_array($payment['status'],['paid','sent'],true)){
                    $settled[$payment['channel']][$payment['expectedDate']]=true;
                }elseif($payment['status']==='pending'){
                    $pendingIds[$payment['id']]=true;
                }
            }
            if($periodView){
                $datedForecast=array_filter($forecast['periodItems'],static fn(array $item):bool=>($item['amountCents']??0)>0);
                [$period,$forecast['periods']]=PaymentPeriods::schedule(array_column($datedForecast,'date'),$dates,
                    $from,$to,$forecast['today'],$periodStart);
                $from=$period['start'];$to=$period['end'];
            }
            $outstanding=static fn(array $item):bool=>PaymentApproval::isApproved($item)||(($item['source']??null)==='manual'
                ? isset($pendingIds[$item['id']]) : !isset($settled[$item['channel']][$item['date']]));
            $periodItems=array_values(array_filter($forecast['periodItems'],$outstanding));
            if($periodView)foreach(['items','pendingChanges'] as $field){
                if(isset($forecast[$field]))$forecast[$field]=array_values(array_filter($forecast[$field],$outstanding));
            }
            $published=[];$officialAmounts=[];
            foreach($periodItems as $item){
                if(($item['source']??null)==='manual')$published[(string)$item['id']]=true;
                if(($item['source']??null)==='marketplace'&&$item['verification']==='confirmed'&&empty($item['adjusted']))
                    $officialAmounts[$item['channel']][$item['date']][$item['amountCents']]=true;
            }
            $historic = array_filter($payments,static fn(array $p):bool=>$p['status']==='pending'
                &&$p['expectedDate']<$forecast['today']&&!isset($published[(string)$p['id']]));
            $historic=array_filter($historic,static fn(array $p):bool=>($p['source']??null)!==UpcomingManualPayout::SOURCE
                ||($p['verification']??null)==='confirmed'
                ||!isset($officialAmounts[$p['channel']][$p['expectedDate']][$p['expectedCents']]));
            $historicalItems=UpcomingPayments::snapshot($historic,$allowed,'0001-01-01')['items'];
            array_push($periodItems,...$historicalItems);
            $awaitingConfirmation=self::awaitingConfirmation($payments,$periodItems,$forecast['today'],$channel,$admin);
            if($periodView){
                $forecast['periodItems']=$periodItems;
                $forecast['reportedItems']=[];
                if(in_array($channel,['all','Pazarama'],true)){
                    foreach($payments as $payment){
                        if($payment['channel']!=='Pazarama'||$payment['status']!=='sent'||empty($payment['expectedDate'])
                            ||$payment['expectedCents']<=0||!empty($payment['archivedAt']))continue;
                        $forecast['reportedItems'][]=['id'=>'reported:'.$payment['id'],'channel'=>$payment['channel'],
                            'date'=>$payment['expectedDate'],'amountCents'=>$payment['expectedCents'],'source'=>'reported'];
                    }
                }
            }
            if($periodView&&$admin&&$historicalItems){
                $includedIds=array_flip(array_column($historicalItems,'id'));
                foreach($historic as $payment){
                    if(isset($includedIds[$payment['id']]))$forecast['manualRecords'][]=$payment;
                }
            }
        }
        $items=[];$undatedItems=[];$legacyItems=[];$earningsItems=[];$undatedCents=0;$summary=['estimatedCents'=>0,'confirmedCents'=>0,'receivedCents'=>0,'sentCents'=>0];
        $missingPaymentChannels=[];
        foreach($payments as $p) {
            if($channel!=='all'&&$p['channel']!==$channel)continue;
            $expected=$p['expectedDate']>=$from&&$p['expectedDate']<=$to;
            $received=$p['status']==='paid'&&$p['paidDate']>=$from&&$p['paidDate']<=$to;
            $undated=$p['expectedDate']===''&&$p['status']!=='paid';
            if(!$expected&&!$received&&!$undated)continue;
            if($periodView&&$p['status']==='paid'&&!$received)continue;
            $verified=($p['verification']??'estimated')==='confirmed'&&!empty($p['verificationSource']);
            $p['verification']=$verified?'confirmed':'estimated';$p['verificationSource']=$verified?$p['verificationSource']:'';
            $p['calendarDate']=$p['status']==='paid'?$p['paidDate']:$p['expectedDate'];
            $p['inCalendar']=$p['calendarDate']>=$from&&$p['calendarDate']<=$to;
            if($undated){$p['inCalendar']=false;$undatedItems[]=$p;$undatedCents+=(int)$p['expectedCents'];continue;}
            // A saved bank receipt is reported, not final, until an Omnigo operator approves it.
            if($p['status']==='paid') {if($received)$summary[PaymentApproval::isApproved($p)?'receivedCents':'sentCents']+=(int)$p['actualCents'];}
            elseif($p['status']==='sent'&&$expected)$summary['sentCents']+=(int)$p['expectedCents'];
            elseif($expected)$summary[$verified?'confirmedCents':'estimatedCents']+=(int)$p['expectedCents'];
            $items[]=$p;
            if(count($items)>5000)Http::fail(422,'Bu dönem çok fazla hakediş içeriyor. Daha kısa bir tarih aralığı seçin.');
        }
        usort($items,fn($a,$b)=>strcmp($a['calendarDate'],$b['calendarDate'])?:($a['id']<=>$b['id']));
        $marketplacePaidOrders=null;
        $saleEarnings=[];
        if(in_array('Trendyol',$allowed,true)&&in_array($channel,['all','Trendyol'],true)){
            $published=TrendyolPaymentOrderSync::latest($this->db,$company);
            if($published){
                $orders=array_filter($published['items'],static fn(array $row):bool=>$row['expectedDate']>=$from&&$row['expectedDate']<=$to);
                $marketplacePaidOrders=['checkedAt'=>$published['checkedAt'],'items'=>array_values($orders)];
                $saleEarnings=TrendyolPaymentOrderSync::earnings($published,$from,$to);
            }
        }
        $marketplaceFinancials=[
            ...$saleEarnings,
            ...MarketplaceFinanceRead::report($this->db,$company,$allowed,$channel,$from,$to),
            ...DirectMarketplaceFinance::report($this->db,$company,$allowed,$channel,$from,$to),
        ];
        // Keep empty compatibility fields for older clients; imported records stay in storage.
        return [...compact('from','to','channel','summary','items','undatedItems','undatedCents','legacyItems','earningsItems','missingPaymentChannels'),
            ...($forecast===null?[]:['upcoming'=>$forecast,'awaitingConfirmation'=>$awaitingConfirmation]), ...($periodView?['periodView'=>true]:[]),
            'marketplaces'=>$shopify?array_values(array_unique($allowed)):($forecast['recordChannels']??ShopifyPageScope::names(UpcomingManualPayout::channels($this->db,$company,$channels),false)),
            'archivedItems'=>[],'archivedCount'=>0,'marketplacePaidOrders'=>$marketplacePaidOrders,
            'marketplaceFinancials'=>$marketplaceFinancials];
    }

    /** Reuse the reconciled ledger across all periods without adding to the calendar totals. */
    private static function awaitingConfirmation(array $payments,array $periodItems,string $today,string $channel,bool $admin):array
    {
        $rows=[];
        $manual=[];
        foreach($periodItems as $item){
            if(($channel!=='all'&&$item['channel']!==$channel)||empty($item['date'])||$item['date']>=$today
                ||$item['amountCents']<=0||PaymentApproval::isApproved($item)||!empty($item['sourceUnavailable']))continue;
            if($item['source']==='manual'){
                $manual[$item['id']]=true;
            }else{
                $rows[]=['channel'=>$item['channel'],'date'=>$item['date'],'amountCents'=>$item['amountCents']];
            }
        }
        foreach($payments as $payment){
            if(($channel!=='all'&&$payment['channel']!==$channel)||empty($payment['expectedDate'])
                ||$payment['expectedDate']>=$today||PaymentApproval::isApproved($payment))continue;
            if(!isset($manual[$payment['id']])&&!in_array($payment['status'],['paid','sent'],true))continue;
            $amount=$payment['status']==='paid'?$payment['actualCents']:$payment['expectedCents'];
            if(!is_int($amount)||$amount<=0)continue;
            $rows[]=[...($admin?$payment:['id'=>$payment['id'],'channel'=>$payment['channel'],'status'=>$payment['status']]),
                'date'=>$payment['expectedDate'],'amountCents'=>$amount];
        }
        usort($rows,static fn(array $a,array $b):int=>[$a['date'],$a['channel']]<=>[$b['date'],$b['channel']]);
        return $rows;
    }
}

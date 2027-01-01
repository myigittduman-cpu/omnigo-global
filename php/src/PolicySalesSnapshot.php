<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;

/** Company-scoped local sales projection. Never reuses a result across users or requests. */
final class PolicySalesSnapshot
{
    private readonly bool $customer;
    private readonly array $active;
    private readonly SalesAnalytics $reader;
    private readonly ManualSalesTotals $manual;

    public function __construct(private Database $db,private array $user,private int $company,
        private DateTimeImmutable $clock,string $earliest,?HistoricalSalesArchive $archive=null)
    {
        $this->active=array_values(array_filter(CustomerMarketplaces::activeNames($db,$company),MarketplaceVisibility::visible(...)));
        $this->customer=$user['role']==='client';
        $this->manual=ManualSalesTotals::load($db,$company,$earliest,$clock->format('Y-m-d'));
        $this->reader=new SalesAnalytics($db,new UndeliveredSalesReader($db,companies:[]),$archive,manualTotals:$this->manual);
    }

    public static function channels(Database $db,int $company,array $user,string $from,string $to,?array $active=null):array
    {
        $active??=array_filter(CustomerMarketplaces::activeNames($db,$company),MarketplaceVisibility::visible(...));
        // Hiding or disconnecting a store cannot remove verified orders from its historical turnover.
        // A dormant channel is not a zero-sales listing in other periods.
        $reader=null;
        foreach(CustomerMarketplaces::pageChannels($db,$company,$user,'all') as $item){
            $name=$item['name'];
            if((empty($item['historical'])&&empty($item['hidden']))||in_array($name,$active,true)||!MarketplaceVisibility::visible($name))continue;
            $reader??=new SalesAnalytics($db,new UndeliveredSalesReader($db,companies:[]));
            try{
                $history=$reader->report($user,$company,$name,$from,$to,0,1,historyPreset:true,summaryOnly:true);
                if(($history['totals']['orders']??0)>0)$active[]=$name;
            }catch(HttpError $error){
                if($error->getCode()!==404)throw $error;
            }
        }
        return array_values($active);
    }

    public static function covered(array $report,string $to):bool
    {
        return !empty($report['available'])&&empty($report['partialHistory'])&&isset($report['asOf'])
            &&SalesCalendar::day($report['asOf'])>=$to;
    }

    /** The same paid/approved orders and missing-sale credits as month closing, grouped by Istanbul date. */
    public static function web(Database $db,int $company,DateTimeImmutable $start,DateTimeImmutable $end,
        ManualSalesTotals $manual,bool $customer):array
    {
        $manual=clone $manual;
        $reports=[];
        $from=$start->format('Y-m-d');
        $to=$end->format('Y-m-d');
        foreach((new AdminMonthClosing($db))->webPeriods($company,$start,$end,$manual) as $channel=>$source){
            $base=['channel'=>$channel,'available'=>false,'hasMore'=>false,'products'=>[],'days'=>[],
                'salesPolicy'=>true,'missingProductOrders'=>0,'unknownQuantities'=>0,
                'partialHistory'=>!empty($source['partial']),'asOf'=>$end->format('Y-m-d\TH:i:s.uP'),
                'coverageStart'=>$start->format(DATE_ATOM),'coverageFrom'=>$from];
            if(!isset($source['orders'],$source['gross'])){
                $reports[$channel]=$base+['message'=>'Web siparişleri doğrulanamadı.'];
                continue;
            }
            $make=static function(int $orders,int $gross,int $panel=0)use($customer):array{
                $row=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,
                    'orders'=>$orders,'salesOrders'=>$orders,'grossCents'=>$gross,'netCents'=>$gross,'panelSalesCents'=>$gross,
                    'turnoverCents'=>$gross,'salesTurnoverCents'=>$gross,'panelCancellationCents'=>$panel,
                    'orderedUnits'=>$orders?null:0,'soldUnits'=>$orders?null:0];
                SalesPolicy::decorate($row,$customer);
                return $row;
            };
            $days=[];
            foreach($source['days']??[] as $key=>$day)$days[$key]=$make($day['orders'],$day['gross']);
            $manual->applyDays($days,$channel,$from,$to,$customer);
            foreach($days as $key=>$day)$days[$key]=$make($day['orders'],$day['turnoverCents'],$day['panelCancellationCents']??0);
            $reports[$channel]=[...$base,'available'=>true,'refundsVerified'=>true,'days'=>$days,
                'totals'=>$make($source['orders'],$source['gross'],$source['panel'])];
        }
        return $reports;
    }

    /** Request only aggregated values. Do not fetch product images or materialize product breakdowns here. */
    public function read(string $from,string $to,bool $history=false):array
    {
        if($from<SalesPolicy::START||$from>$to)throw new \InvalidArgumentException('Invalid sales period');
        $start=new DateTimeImmutable($from,$this->clock->getTimezone());
        $end=min($this->clock,(new DateTimeImmutable($to,$this->clock->getTimezone()))->setTime(23,59,59,999999));
        $reports=[];
        foreach(self::channels($this->db,$this->company,$this->user,$from,$to,$this->active) as $channel){
            try{
                $reports[$channel]=$this->reader->report($this->user,$this->company,$channel,$from,$to,0,1,
                    $this->clock,$history,summaryOnly:true);
            }catch(\Throwable $error){
                error_log('Sales period read unavailable ('.get_class($error).')');
                $reports[$channel]=['channel'=>$channel,'available'=>false];
            }
        }
        return $reports+self::web($this->db,$this->company,$start,$end,$this->manual,$this->customer);
    }

    /** Reuse the current month if every day is verified. An incomplete month may still have a complete day. */
    private function today(array $current,string $today):array
    {
        $daily=[];
        foreach($current as $channel=>$report){
            if(!self::covered($report,$today)||empty($report['refundsVerified']))return $this->read($today,$today);
            $day=$report['days'][$today]??['orders'=>0,'policyRevenueCents'=>0];
            if(empty($day['orders'])&&!in_array($channel,$this->active,true)&&isset(MarketplaceSalesSummary::REPORT_PROVIDERS[$channel]))continue;
            $daily[$channel]=['available'=>true,'totals'=>$day,'asOf'=>$report['asOf']];
        }
        return $daily;
    }

    public static function home(array $reports,string $day,bool $money,bool $daily,bool $endpoint=false):array
    {
        $rows=[];
        $partial=!$reports;
        foreach($reports as $channel=>$report){
            $valid=self::covered($report,$day);
            $totals=$report['totals']??[];
            $orders=$valid?($totals['orders']??null):null;
            $amount=$valid?($totals['policyRevenueCents']??null):null;
            $partial=$partial||!isset($orders)||($money&&!isset($amount));
            $row=compact('channel','orders');
            if($money)$row[$endpoint?'grossCents':'turnoverCents']=$amount;
            $rows[]=$row;
        }
        return [($daily?'date':'month')=>$daily?$day:substr($day,0,7),'channels'=>$rows,
            'showAmounts'=>$money,'unified'=>true,'partial'=>$partial];
    }

    /** Preserve all non-financial fields and apply normal dashboard permission filtering afterwards. */
    public function dashboard(array &$data,string $month,?array $range):void
    {
        $today=$this->clock->format('Y-m-d');
        $begin=substr($today,0,7).'-01';
        $from=$range['from']??$month.'-01';
        $to=min($today,$range['to']??(new DateTimeImmutable($from,$this->clock->getTimezone()))->format('Y-m-t'));
        $current=$this->read($begin,$today);
        $daily=$begin===$today?$current:$this->today($current,$today);
        $data['policyHome']=[$daily,$current];
        $market=&$data['marketplaceSales'];
        $selected=null;
        if(!$this->customer){
            $windows=SalesPeriodMetrics::windows($this->clock);
            foreach($windows as $key=>[$start,$end]){
                $first=$start->format('Y-m-d');
                $last=$end->format('Y-m-d');
                if($first<SalesPolicy::START)continue;
                $reports=$first===$begin&&$last===$today?$current:$this->read($first,$last);
                $this->metrics($market,$key,$reports,$first,$last);
                if($first===$from&&$last===$to)$selected=$reports;
            }
        }else{
            $market['currentMonthTurnoverCents']=self::sum($current,$today)['policyRevenueCents'];
        }
        if($from<SalesPolicy::START||$from>$to)return;
        $selected??=($from===$begin&&$to===$today)?$current:
            (($from===$today&&$to===$today)?$daily:$this->read($from,$to,true));
        $data['sales']=[];
        $summary=self::sum($selected,$to);
        foreach($selected as $channel=>$report){
            $values=self::values($report,$to);
            $data['sales'][]=['channel'=>$channel,'month'=>$month,'integration'=>MarketplaceSalesSummary::REPORT_PROVIDERS[$channel]??'website',
                'source'=>'Seçili tarih aralığındaki sipariş kayıtları','updated'=>$report['asOf']??null,...$values];
        }
        $data['summary']=array_replace($data['summary'],$summary);
        $data['salesPartial']=$summary['partial'];
        if($this->customer)unset($data['summary']['panelCancellationCents'],$data['summary']['closingBreakdown']);
    }

    private function metrics(array &$market,string $key,array $reports,string $first,string $last):void
    {
        foreach($reports as $channel=>$report){
            $fields=self::values($report,$last);
            $fields['missingChannels']=$fields['partial']?['coverage'=>[$channel]]:[];
            $market['periodMetrics'][$channel][$key]=array_replace($market['periodMetrics'][$channel][$key]??[],
                ['from'=>$first,'to'=>$last,...$fields]);
        }
        $missing=array_keys(array_filter($reports,static fn(array $report):bool=>self::values($report,$last)['partial']));
        $market['periodMetrics']['all'][$key]=['from'=>$first,'to'=>$last,'coverageFrom'=>null,
            'missingChannels'=>$missing?['coverage'=>$missing]:[],...self::sum($reports,$last)];
    }

    private const FIELDS=['orders','grossCents','returnCents','cancelCents','netCents','turnoverCents','salesTurnoverCents',
        'cancelledTurnoverCents','returnedOrders','cancelledOrders','policyGrossCents','policyAdjustmentCents','policyRevenueCents'];

    private static function values(array $report,string $to):array
    {
        $covered=self::covered($report,$to);
        $source=$report['totals']??[];
        $row=[];
        foreach(self::FIELDS as $field)$row[$field]=$covered?($source[$field]??null):null;
        if(isset($source['panelCancellationCents'])){
            $row['closingBreakdown']=true;
            $row['panelCancellationCents']=$source['panelCancellationCents'];
        }
        $row['salesOrders']=$row['orders'];
        $row['refundsVerified']=$covered&&!empty($report['refundsVerified']);
        $row['partial']=!isset($row['orders'],$row['policyRevenueCents']);
        return $row;
    }

    private static function sum(array $reports,string $to):array
    {
        $total=array_fill_keys(self::FIELDS,$reports?0:null);
        $total['refundsVerified']=(bool)$reports;
        foreach($reports as $report){
            $row=self::values($report,$to);
            foreach(self::FIELDS as $key)$total[$key]=isset($total[$key],$row[$key])?$total[$key]+$row[$key]:null;
            if(isset($row['panelCancellationCents'])){
                $total['closingBreakdown']=true;
                $total['panelCancellationCents']=($total['panelCancellationCents']??0)+$row['panelCancellationCents'];
            }
            $total['refundsVerified']=$total['refundsVerified']&&$row['refundsVerified'];
        }
        $total['salesOrders']=$total['orders'];
        $total['partial']=!isset($total['orders'],$total['policyRevenueCents']);
        $total['averageCents']=$total['orders']&&isset($total['policyRevenueCents'])?(int)round($total['policyRevenueCents']/$total['orders']):null;
        return $total;
    }
}

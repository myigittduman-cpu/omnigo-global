<?php
declare(strict_types=1);
namespace Omnigo;

/** One request and company only. Manual amounts are informative, only missing sales increase revenue. */
final class ManualSalesTotals
{
    private array $daily=[];
    private array $references=[];
    private array $included=[];
    private array $resolved=[];
    private array $credits=[];

    public function __construct(array $entries,private ?Database $db=null,private int $company=0,private ?DeliveryCipher $cipher=null)
    {
        foreach($entries as $entry){
            $channel=$entry['channel'];
            $date=$entry['date'];
            $this->daily[$channel][$date]=($this->daily[$channel][$date]??0)+$entry['amountCents'];
            // Unidentified legacy notes cannot establish a missing sale.
            if(isset($entry['orderNumber'])){
                $this->references[$channel][$entry['month']][$entry['orderNumber']]=[$date,$entry['amountCents']];
            }
        }
    }

    public static function load(Database $db,int $company,string $from,string $to):self
    {
        return new self($to<SalesPolicy::START||$to<$from?[]:
            (new ManualClosingEntries($db))->entries($company,max($from,SalesPolicy::START),$to),$db,$company);
    }

    public function amount(string $channel,string $from,string $to):int
    {
        return self::rangeSum($this->daily[$channel]??[],$from,$to);
    }

    private static function rangeSum(array $days,string $from,string $to):int
    {
        $amount=0;
        foreach($days as $day=>$value)if($day>=$from&&$day<=$to)$amount+=$value;
        return $amount;
    }

    /** Gross is compared before approved refunds. A manual entry cannot reverse a buyer deduction. */
    public function observe(string $channel,string $month,mixed $reference,?int $gross):void
    {
        $number=ManualClosingEntries::normalizeOrderNumber(is_int($reference)?(string)$reference:$reference);
        if($number===null||!isset($this->references[$channel][$month][$number]))return;
        if(!isset($gross)||$gross<0)throw new \UnexpectedValueException('Unverified order amount');
        $this->included[$channel][$month][$number]=($this->included[$channel][$month][$number]??0)+$gross;
    }

    /** Pazarama stores a UUID in its sales snapshot and a different, visible number in the order. */
    private function observePazarama(array $orders):void
    {
        foreach(array_chunk($orders,100,true) as $batch){
            $ids=array_keys($batch);
            $keys=array_unique([...$ids,...array_map('strtoupper',$ids)]);
            $marks=implode(',',array_fill(0,count($keys),'?'));
            $rows=$this->db->all("SELECT external_id,payload FROM delivery_orders WHERE company_id=? AND provider=? AND external_id IN ($marks)",
                [$this->company,'Pazarama',...$keys]);
            foreach($rows as $row){
                $id=strtolower($row['external_id']);
                if(!isset($batch[$id]))continue;
                $cipher=$this->cipher??=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
                $order=$cipher->open($this->company,'order:Pazarama:'.$row['external_id'],$row['payload']);
                if(($order['provider']??null)!=='Pazarama'||strtolower($order['externalId']??'')!==$id)
                    throw new \UnexpectedValueException('Inconsistent marketplace identity');
                [$month,$gross]=$batch[$id];
                $this->observe('Pazarama',$month,$order['orderNumber']??null,$gross);
                unset($batch[$id]);
            }
        }
    }

    public function missing(string $channel,string $from,string $to):int
    {
        if(!isset($this->references[$channel]))return 0;
        if(!isset($this->resolved[$channel])){
            $references=$this->references[$channel];
            $provider=MarketplaceSalesSummary::REPORT_PROVIDERS[$channel]??null;
            if($provider!==null&&$this->db!==null){
                $months=array_keys($references);
                $reader=new SalesAnalytics($this->db,new UndeliveredSalesReader($this->db,companies:[]));
                $pazarama=[];
                foreach($reader->includedOrders($this->company,$provider,min($months),max($months)) as [$month,$number,$gross]){
                    if(!isset($references[$month]))continue;
                    $this->observe($channel,$month,$number,$gross);
                    if($provider==='pazarama'&&is_string($number)){
                        $pazarama[strtolower($number)]=[$month,$gross];
                    }
                }
                if($pazarama)$this->observePazarama($pazarama);
            }
            $credits=[];
            foreach($references as $month=>$orders){
                foreach($orders as $number=>[$date,$amount]){
                    $present=$this->included[$channel][$month][$number]??0;
                    $credits[$date]=($credits[$date]??0)+max(0,$amount-$present);
                }
            }
            $this->credits[$channel]=$credits;
            $this->resolved[$channel]=true;
        }
        return self::rangeSum($this->credits[$channel],$from,$to);
    }

    public function apply(array &$row,string $channel,string $from,string $to):void
    {
        $row['panelCancellationCents']=$this->amount($channel,$from,$to);
        if(!$row['panelCancellationCents'])return;
        $credit=$this->missing($channel,$from,$to);
        foreach(['turnoverCents','salesTurnoverCents'] as $field){
            if(isset($row[$field]))$row[$field]+=$credit;
        }
    }

    public function applyPeriod(array &$period,string $channel):void
    {
        if($period['from']>=SalesPolicy::START)$this->apply($period,$channel,$period['from'],$period['to']);
        if(isset($period['previous']))$this->applyPeriod($period['previous'],$channel);
    }

    public function applyDays(array &$days,string $channel,string $from,string $to,bool $customerView=false):void
    {
        foreach($this->daily[$channel]??[] as $day=>$value){
            if($day<$from||$day>$to)continue;
            if($customerView&&!$this->missing($channel,$day,$day))continue;
            $days[$day]??=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,'salesOrders'=>0];
            $this->apply($days[$day],$channel,$day,$day);
        }
    }
}

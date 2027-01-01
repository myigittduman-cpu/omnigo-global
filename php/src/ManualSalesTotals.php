<?php
declare(strict_types=1);
namespace Omnigo;

/** Request-local index. Only the admin closing screen receives notes or entry identifiers. */
final class ManualSalesTotals
{
    private array $daily=[];

    public function __construct(array $entries)
    {
        foreach($entries as $entry){
            $channel=$entry['channel'];
            $date=$entry['date'];
            $this->daily[$channel][$date]=($this->daily[$channel][$date]??0)+$entry['amountCents'];
        }
    }

    public static function load(Database $db,int $company,string $from,string $to):self
    {
        return new self($to<SalesPolicy::START||$to<$from?[]:
            (new ManualClosingEntries($db))->entries($company,max($from,SalesPolicy::START),$to));
    }

    public function amount(string $channel,string $from,string $to):int
    {
        $amount=0;
        foreach($this->daily[$channel]??[] as $day=>$value){
            if($day>=$from&&$day<=$to)$amount+=$value;
        }
        return $amount;
    }

    public function applyPeriod(array &$period,string $channel):void
    {
        if($period['from']>=SalesPolicy::START){
            $period['panelCancellationCents']=$this->amount($channel,$period['from'],$period['to']);
        }
        if(isset($period['previous']))$this->applyPeriod($period['previous'],$channel);
    }

    public function applyDays(array &$days,string $channel,string $from,string $to):void
    {
        foreach($this->daily[$channel]??[] as $day=>$value){
            if($day<$from||$day>$to)continue;
            $days[$day]??=[...SalesCalendar::ZERO,...SourceSalesAmounts::ZERO,...TurnoverAmounts::ZERO,...TurnoverAmounts::ORDER_COUNTS,'salesOrders'=>0];
            $days[$day]['panelCancellationCents']=$value;
        }
    }
}

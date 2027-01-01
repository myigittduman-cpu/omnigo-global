<?php
declare(strict_types=1);
namespace Omnigo;

use DateTimeImmutable;
use DateTimeZone;

/** Keep verified closing amounts separate from live feed quality and channel configuration. */
final class ClosingDashboard
{
    public static function archive(DateTimeZone $zone):array
    {
        $from=new DateTimeImmutable(ClosingSales::MONTH.'-01 00:00:00',$zone);
        return ['from'=>$from,'untilExclusive'=>$from->modify('+1 month'),'orders'=>[],'refundsVerified'=>true];
    }

    public static function covers(?ClosingSales $statement,DateTimeImmutable $start,DateTimeImmutable $end):bool
    {
        return $statement!==null&&$start<=$end&&$start->format('Y-m')===ClosingSales::MONTH&&$end->format('Y-m')===ClosingSales::MONTH;
    }

    public static function period(array $period,?ClosingSales $statement,bool $customerView,bool $direct,array $state):array
    {
        $previous=$period['previous']??null;
        if($direct&&(!$statement||substr($period['from'],0,7)!==ClosingSales::MONTH||substr($period['to'],0,7)!==ClosingSales::MONTH)){
            $period=DirectOrderSales::period($period,$state);
        }
        if(!$statement)return $period;
        if(!$customerView&&$statement->overlaps($period['from'],$period['to'])){
            $period['closingBreakdown']=true;
            $period['panelCancellationCents']??=0;
        }
        if($previous)$period['previous']=self::period($previous,$statement,$customerView,$direct,$state);
        return $period;
    }

    /** Called for administrator dashboards only, once the list is scoped and the range is selected. */
    public static function breakdown(array &$result):void
    {
        $channels=array_column($result['marketplaceSales']['channels'],null,'channel');
        $result['closingBreakdown']=$result['summary']['closingBreakdown']=true;
        $result['summary']['panelCancellationCents']=0;
        foreach($result['sales'] as &$sale){
            $period=$channels[$sale['channel']]['periods']['month'];
            $sale['closingBreakdown']=true;
            $sale['panelCancellationCents']=$period['panelCancellationCents']??0;
            $result['summary']['panelCancellationCents']+=$sale['panelCancellationCents'];
        }
        unset($sale);
    }
}

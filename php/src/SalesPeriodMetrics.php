<?php
declare(strict_types=1);
namespace Omnigo;

/** Istanbul calendar periods calculated from the same sales snapshot as the workspace. */
final class SalesPeriodMetrics
{
    private const FIELDS=[
        'turnoverCents'=>'turnover','salesTurnoverCents'=>'salesTurnover',
        'cancelledTurnoverCents'=>'cancelledTurnover','returnCents'=>'returns',
        'orders'=>'orders','cancelledOrders'=>'cancellations','returnedOrders'=>'returned',
    ];

    public static function windows(\DateTimeImmutable $clock): array
    {
        $month=$clock->modify('first day of this month')->setTime(0,0);
        return [
            'month'=>[$month,$clock],
            'previousMonth'=>[$month->modify('-1 month'),$month->modify('-1 second')],
            'year'=>[$month->setDate((int)$month->format('Y'),1,1),$clock],

        ];
    }

    public static function marketplace(array $orders,array $windows,\DateTimeImmutable $from,\DateTimeImmutable $through,bool $refundsVerified,bool $customerView=false,bool $direct=false,array $state=[],?ClosingSales $closing=null,bool $salesView=false): array
    {
        $periods=[];
        foreach($windows as $key=>[$start,$end]){
            $value=SalesSummaryPeriods::window($orders,$start,$end,$from,$through);
            if(!$value['available'])continue;
            if($direct&&!ClosingDashboard::covers($closing,$start,$end))$value=DirectOrderSales::period($value,$state);
            $policyPeriod=$salesView&&$value['from']>=SalesPolicy::START;
            $periods[$key]=[
                'turnoverCents'=>$value[$customerView&&!$policyPeriod?'salesTurnoverCents':'turnoverCents'],
                'returnCents'=>$refundsVerified?$value['returnCents']:null,
                'salesTurnoverCents'=>$value['salesTurnoverCents'],
                'cancelledTurnoverCents'=>$value['cancelledTurnoverCents'],
                'cancelledOrders'=>$value['cancelledOrders'],
                'returnedOrders'=>$refundsVerified?$value['returnedOrders']:null,
                'salesOrders'=>$policyPeriod?$value['orders']:$value['salesOrders'],
                'orders'=>$value[$customerView&&!$policyPeriod?'salesOrders':'orders'],
                'partial'=>$value['partial'],
                'availableFrom'=>max($start,$from)->format('Y-m-d'),
            ];
            if(!$customerView&&(!empty($value['closingBreakdown'])||$closing?->overlaps($value['from'],$value['to']))){
                $periods[$key]['closingBreakdown']=true;
                $periods[$key]['panelCancellationCents']=$value['panelCancellationCents']??0;
            }
            if($policyPeriod)SalesPolicy::decorate($periods[$key],$customerView,$refundsVerified);
            if($direct&&!$customerView&&$value['orders']>0&&$value['turnoverCents']===null){
                $verified=0;
                $lower=max($start,$from);
                $upper=min($end,$through);
                foreach($orders as $order){
                    if($order['at']<$lower||$order['at']>$upper||($order['orders']??0)<=0)continue;
                    $amount=$order['turnoverCents']??null;
                    if(is_int($amount)&&$amount>0)$verified+=$amount;
                }
                if($verified>0)$periods[$key]['verifiedTurnoverCents']=$verified;
            }
        }
        return $periods;
    }

    public static function summarize(array $windows,array $channels,bool $allowPartial=true,array $periodOnly=[],bool $salesView=false,bool $customerView=false): array
    {
        $groups=['all'=>$channels];
        foreach($channels as $channel=>$periods)$groups[$channel]=[$channel=>$periods];
        $summary=[];
        foreach($groups as $name=>$base){
            foreach($windows as $key=>[$from,$to]){
                $group=$base;
                // Archived channels contribute only to periods where they have a report row.
                foreach($periodOnly as $channel)if(!isset($group[$channel][$key]))unset($group[$channel]);
                if(!$group&&$name!=='all')continue;
                $available=array_column($group,$key);
                $metrics=[];
                if(in_array(true,array_column($available,'closingBreakdown'),true)){
                    $metrics['closingBreakdown']=true;
                    $metrics['panelCancellationCents']=array_sum(array_column($available,'panelCancellationCents'));
                }
                $missing=[];
                foreach($group as $channel=>$periods){
                    if(!empty($periods[$key]['partial']))$missing['coverage'][]=(string)$channel;
                }
                foreach(self::FIELDS as $field=>$label){
                    $sum=null;
                    $requireAll=!$allowPartial||in_array($field,['returnCents','returnedOrders'],true);
                    $unverified=false;
                    foreach($group as $channel=>$periods){
                        $value=$periods[$key][$field]??null;
                        if(!is_int($value)){
                            $missing[$label][]=(string)$channel;
                            if(isset($periods[$key]))$unverified=true;
                            $value=$allowPartial&&$field==='turnoverCents'?($periods[$key]['verifiedTurnoverCents']??null):null;
                            if(!is_int($value))continue;
                        }
                        $sum=($sum??0)+$value;
                    }
                    // Never deduct a partial refund amount from a wider turnover total.
                    $metrics[$field]=$requireAll&&$unverified?null:$sum;
                }
                $sameCoverage=($missing['turnover']??[])===($missing['orders']??[]);
                $metrics['averageCents']=$sameCoverage&&$metrics['orders']>0&&$metrics['turnoverCents']!==null
                    ?(int)round($metrics['turnoverCents']/$metrics['orders']):null;
                if($salesView&&$from->format('Y-m-d')>=SalesPolicy::START){
                    SalesPolicy::decorate($metrics,$customerView,isset($metrics['returnCents']));
                }
                $availableFrom=$available?min(array_column($available,'availableFrom')):null;
                $summary[$name][$key]=[
                    'from'=>$availableFrom??$from->format('Y-m-d'),'to'=>$to->format('Y-m-d'),...$metrics,
                    'coverageFrom'=>$availableFrom!==null&&$availableFrom>$from->format('Y-m-d')?$availableFrom:null,
                    'missingChannels'=>$missing,
                    'partial'=>$available&&(isset($missing['turnover'])||isset($missing['salesTurnover'])
                        ||isset($missing['cancelledTurnover'])||isset($missing['returns'])
                        ||in_array(true,array_column($available,'partial'),true)),
                ];
            }
        }
        return $summary;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Builds an order reference from API packages, independently of locally published orders. */
final class TrendyolReconciliation
{
    public static function initialize(array &$state,int $now):void
    {
        if(isset($state['auditFrom'])){
            // Recheck late changes before they age out of the order API. The existing
            // replay lane updates only the reference, never stock or shipments.
            if(isset($state['auditNext'])||isset($state['recentScan'])||isset($state['historyScan'])
                ||($state['phase']??null)!=='ready'||empty($state['recentThrough'])
                ||($state['auditCompletedMs']??0)>$now-86400000)return;
            $from=max($state['auditFrom'],$now-85*86400000);
            $end=min($state['recentThrough'],$now-900000);
            if($from>=$end)return;
            $state['auditNext']=$from;
            $state['auditEnd']=$end;
            return;
        }
        $state['auditFrom']=max($state['coverageStart'],$now-89*86400000);
        if(!empty($state['ordersPublished'])){
            $state['auditNext']=$state['auditFrom'];
            $state['auditEnd']=$now;
        }else{
            $state['auditCompletedMs']=$now;
        }
    }

    public static function observe(array &$state,array $packages):void
    {
        foreach($packages as $package){
            $mapped=TrendyolOrderMapper::merge($package);
            if(TrendyolOrderMapper::timestamp($package['orderDate'])<$state['auditFrom'])continue;
            $order=$mapped['order'];
            $key=ReconciliationReference::key($order['externalId']);
            $entry=$state['auditOrders'][$key]??['reference'=>$order['externalId'],'month'=>$order['month'],'units'=>[]];
            foreach($mapped['delivery']['trendyolSourceItems'] as $id=>$unit){
                $old=$entry['units'][$id]??null;
                if(!TrendyolOrderMapper::acceptUnit($old,$unit['package'],$unit['origins'],$unit['modified']))continue;
                $entry['units'][$id]=['package'=>$unit['package'],'modified'=>$unit['modified'],
                    'origins'=>array_values(array_unique([...$unit['origins'],...($old['origins']??[])])),
                    'amount'=>$unit['product']['grossCents'],'state'=>$unit['product']['shippingState'],'label'=>$unit['product']['status']];
            }
            $money=SalesCalendar::ZERO;$money['orders']=1;$labels=[];
            ksort($entry['units'],SORT_STRING);
            foreach($entry['units'] as $unit){
                $money['grossCents']+=$unit['amount'];
                if(in_array($unit['state'],['cancelled','undelivered'],true))$money['cancelCents']+=$unit['amount'];
                if($unit['state']==='returned')$money['returnCents']+=$unit['amount'];
                $labels[$unit['state']]??=$unit['label'];
            }
            $entry['money']=ReconciliationReference::money($money);
            $entry['state']=count($labels)===1?reset($labels):'Birden fazla işlem durumu';
            $state['auditOrders'][$key]=$entry;
        }
    }

    public static function publish(array &$state):void
    {
        if(isset($state['auditNext'],$state['auditEnd'])||isset($state['recentScan'])||isset($state['historyScan'])||
           ($state['phase']??'')!=='ready'||empty($state['watermark'])||$state['recentThrough']<$state['auditFrom'])return;
        $orders=[];
        foreach($state['auditOrders']??[] as $key=>$entry){
            $orders[$key]=array_diff_key($entry,['units'=>true]);
            $units=$entry['units']??[];
            if(count($units)!==1)continue;
            $id=array_key_first($units);
            if(($units[$id]['state']??null)==='delivered'&&($units[$id]['amount']??null)===($entry['money'][0]??null)){
                $orders[$key]['deliveredLineId']=(string)$id;
            }
        }
        $state['reconciliationReference']=['version'=>1,'from'=>gmdate('c',(int)ceil($state['auditFrom']/1000)),
            'asOf'=>$state['watermark'],'capturedAt'=>gmdate('c'),'orders'=>$orders,'deliveries'=>[],'shipments'=>[]];
    }

    /** A confirmed full financial refund can coexist with a delivered shipping status. */
    public static function matchesSettlement(array $expected,array $order):bool
    {
        $id=$expected['deliveredLineId']??'';
        $proof=$order['trendyolSettlementRefund']??null;
        if($id===''||!is_array($proof)||($proof['version']??null)!==1||($proof['lineId']??null)!==$id
            ||!is_int($proof['transactionDate']??null)||$proof['transactionDate']<=0
            ||($order['refundsVerified']??false)!==true||($order['externalId']??null)!==$expected['reference']
            ||!is_array($order['products']??null)||count($order['products'])!==1)return false;
        $amount=$proof['amountCents']??null;
        $original=$proof['originalCents']??null;
        $coupon=$proof['couponCancelCents']??null;
        if(!is_int($amount)||$amount<=0||!is_int($original)||!is_int($coupon)||$coupon<0||$original-$coupon!==$amount
            ||$expected['money']!==[$amount,0,0,1]||ReconciliationReference::money($order)!==[$amount,0,$amount,1])return false;
        $line=$order['products'][0]??[];
        return ($line['lineId']??null)===$id&&($line['shippingState']??null)==='delivered'
            &&($line['quantity']??null)===1&&($line['cancelledQuantity']??null)===0&&($line['refundedQuantity']??null)===1
            &&($line['grossCents']??null)===$amount&&($line['returnCents']??null)===$amount
            &&($line['netCents']??null)===0&&($line['netQuantity']??null)===0;
    }

    public static function current(array $state,int $now):bool
    {
        $ref=$state['reconciliationReference']??[];
        return isset($state['auditFrom'],$ref['asOf'])&&!isset($state['auditNext'])&&!isset($state['recentScan'])&&!isset($state['historyScan'])
            &&($state['phase']??null)==='ready'&&($state['watermark']??null)===$ref['asOf']&&strtotime($ref['asOf'])>=$now-300;
    }
}

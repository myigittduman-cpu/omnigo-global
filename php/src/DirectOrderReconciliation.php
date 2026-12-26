<?php
declare(strict_types=1);
namespace Omnigo;

/** Compare a complete, creation-dated API scan with the locally published orders. */
final class DirectOrderReconciliation
{
    public const PROFILES=['ciceksepeti','mediamarkt','amazontr','teknosa','shopify'];
    public const WINDOW=7*86400;
    public const INTERVAL=6*3600;
    private const LIMIT=10000;

    public static function append(array &$orders,array $page): void
    {
        foreach($page as $order){
            $key=ReconciliationReference::key($order['externalId']);
            $current=self::project($order);
            if(isset($orders[$key])){
                $previous=$orders[$key];
                if($previous['createdAt']!==$current['createdAt']||$previous['amount']!==$current['amount']
                    ||($previous['financial']??null)!==($current['financial']??null))throw new SyncFailure(409);
                if(isset($order['directLineStates'])){
                    foreach(array_intersect_key($current['lines'],$previous['lines']) as $id=>$line)
                        if($line!==$previous['lines'][$id])throw new SyncFailure(409);
                    $current['lines']+=$previous['lines'];
                }elseif($previous!==$current)throw new SyncFailure(409);
                ksort($current['lines']);
            }
            $orders[$key]=$current;
        }
        if(count($orders)>self::LIMIT)throw new SyncFailure(422);
    }

    /** Keep an unresolved window visible until a full comparison covers it. */
    public static function record(array &$state,array $check):void
    {
        $prior=$state['comparison']??[];
        $open=$state['openRanges']??[];
        if(!$open&&($prior['total']??0)>0)$open[$prior['from']]=$prior;
        $retry=!empty($state['rechecking']);
        $last=$state['lastCurrent']??$prior;
        $check['verifiedSince']=DirectOrderSales::continuousStart($state['lastCurrent']??$prior,$check);
        if(!$retry||$check['through']===$last['through'])$last=$check;
        foreach($open as $key=>$issue){
            if($check['from']<=$issue['from']&&$check['through']>=$issue['through'])unset($open[$key]);
        }
        if($check['total']>0){
            // A later same-day scan can include a new discrepancy outside the first window.
            $open[$check['from']]=$check;
            // Keep both edges of overlapping seven-day windows. Never compact disjoint ranges.
            $day=substr($check['from'],0,10);
            $windows=array_filter($open,static fn($item)=>substr($item['from'],0,10)===$day
                &&strtotime($item['through'])-strtotime($item['from'])===self::WINDOW);
            if(count($windows)>2){
                ksort($windows);
                foreach(array_slice(array_keys($windows),1,-1) as $key)unset($open[$key]);
            }
        }
        unset($state['rechecking'],$state['lastCurrent'],$state['retryRange'],$state['openRanges']);
        $state['lastThrough']=strtotime($last['through']);
        $state['comparison']=$last;
        if($open){
            $state['lastCurrent']=$last;
            $state['openRanges']=$open;
            $state['retryRange']=!$retry;
            $state['comparison']=reset($open);
        }
    }

    public static function compare(Database $db,int $company,string $provider,array $expected,int $from,int $through): array
    {
        $field=$db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"JSON_EXTRACT(payload,'$.createdAt')";
        $rows=$db->all("SELECT external_id,payload FROM recent_orders WHERE company_id=? AND provider=?
            AND $field BETWEEN ? AND ? LIMIT ".(self::LIMIT+1),[$company,$provider,gmdate('c',$from),gmdate('c',$through)]);
        if(count($rows)>self::LIMIT)throw new SyncFailure(422);
        $counts=array_fill_keys(['missing','unexpected','period','status','lines','amount'],0);
        $actual=[];$matched=0;$amountChecked=0;$remainingChecked=0;
        foreach($rows as $row){
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            $actual[ReconciliationReference::key($row['external_id'])]=self::project($order);
        }
        foreach($expected as $key=>$order){
            if(!isset($actual[$key])){$counts['missing']++;continue;}
            $local=$actual[$key];unset($actual[$key]);
            $period=$order['createdAt']!==$local['createdAt'];
            $status=$order['state']!==$local['state'];
            $lines=array_map(static fn($line)=>[$line[0],$line[1]],$order['lines'])
                !==array_map(static fn($line)=>[$line[0],$line[1]],$local['lines']);
            $status=$status||(!$lines&&array_column($order['lines'],2)!==array_column($local['lines'],2));
            if($order['amount']!==null)$amountChecked++;
            $amount=($order['amount']!==null&&$order['amount']!==$local['amount'])
                ||($order['financial']??null)!==($local['financial']??null);
            // A zero balance after cancellation does not establish the original checkout total.
            if($provider==='amazontr'&&($order['amazonRemainingCents']??null)===0
                &&isset($local['amazonRemainingCents'])){
                $remainingChecked++;
                $amount=$amount||$local['amazonRemainingCents']!==0;
            }
            if($period)$counts['period']++;
            if($status)$counts['status']++;
            if($lines)$counts['lines']++;
            if($amount)$counts['amount']++;
            if(!$period&&!$status&&!$lines&&!$amount)$matched++;
        }
        $counts['unexpected']=count($actual);
        $total=array_sum($counts);
        return ['state'=>$total?'issue':($expected?'healthy':'empty'),'checkedAt'=>gmdate('c'),
            'from'=>gmdate('c',$from),'through'=>gmdate('c',$through),'orderCount'=>count($expected),
            'matchedCount'=>$matched,'amountChecked'=>$amountChecked,'counts'=>$counts,'total'=>$total,
            ...($provider==='amazontr'?['remainingChecked'=>$remainingChecked]:[])];
    }

    private static function project(array $order): array
    {
        $lines=[];$lineStates=$order['directLineStates']??[];
        foreach($order['products'] as $line)$lines[ReconciliationReference::key($line['lineId'])]=[
            ReconciliationReference::key(trim((string)$line['sku'])),(int)$line['quantity'],$lineStates[$line['lineId']]??null,
        ];
        ksort($lines);
        $result=['createdAt'=>gmdate('c',strtotime($order['createdAt'])),
            'state'=>$lineStates?null:$order['state'],'amount'=>$order['grossCents']??null,'lines'=>$lines];
        if($result['state']==='CANCELED'&&is_int($order['amazonRemainingCents']??null)){
            $result['amazonRemainingCents']=$order['amazonRemainingCents'];
        }
        $sale=$order['miraklSale']??$order['shopifySale']??null;
        if($sale!==null||array_key_exists('shopifyTest',$order)){
            // Compare settlement details even when the current order price has not changed.
            // Store only a fixed-size fingerprint in the multi-page checkpoint.
            $items=[];
            foreach($sale['products']??[] as $line){
                $items[$line['lineId']]=[$line['grossCents'],$line['cancelCents'],$line['returnCents'],
                    $line['quantity'],$line['cancelledQuantity'],$line['netQuantity']];
            }
            ksort($items);
            $result['financial']=ReconciliationReference::key(json_encode([
                $order['shopifyTest']??null,$sale['grossCents']??null,$sale['cancelCents']??null,$sale['returnCents']??null,$items
            ],JSON_THROW_ON_ERROR));
        }
        return $result;
    }
}

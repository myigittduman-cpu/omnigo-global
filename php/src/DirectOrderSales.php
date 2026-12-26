<?php
declare(strict_types=1);
namespace Omnigo;

/** Financial projection of order-only snapshots. No changes to stock, delivery or the source order. */
final class DirectOrderSales
{
    public const PROVIDERS=[
        DirectMarketplaceTransfers::LABELS['amazontr']=>'amazontr',
        DirectMarketplaceTransfers::LABELS['ciceksepeti']=>'ciceksepeti',
        DirectMarketplaceTransfers::LABELS['teknosa']=>'teknosa',
        DirectMarketplaceTransfers::LABELS['mediamarkt']=>'mediamarkt',
    ];

    public static function supports(string $provider):bool
    {
        return in_array($provider,self::PROVIDERS,true);
    }

    /** Only extend overlapping, complete creation-date checks within the same connection. */
    public static function continuousStart(array $previous,array $current):?int
    {
        $valid=static fn(array $scan):bool=>($scan['total']??null)===0
            &&in_array($scan['state']??null,['healthy','empty'],true);
        $start=strtotime($current['from']??'');
        $end=strtotime($current['through']??'');
        if(!$valid($current)||!$start||!$end||$start>=$end)return null;
        $last=strtotime($previous['through']??'');
        $first=strtotime($previous['from']??'');
        if(!$valid($previous)||!$first||!$last||$first>=$last||$last<$start||$last>$end||$first>$start)return $start;
        $since=$previous['verifiedSince']??null;
        return is_int($since)&&$since>0&&$since<=$first?$since:$first;
    }

    public static function state(Database $db,int $company,string $provider):array
    {
        $key=DirectMarketplaceSyncAdapter::stateKey($company,$provider,'orders');
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
        $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        $through=$state['lastThrough']??null;
        if(!is_int($through)||$through<=0)return [];
        if(isset($state['through']))return ['scanEnd'=>$state['through']];
        // The direct checkpoint tracks updates, not the first complete order date.
        $date=self::dateSql($db);
        $oldest=$db->one("SELECT MIN($date) AS first_date FROM recent_orders WHERE company_id=? AND provider=?",[$company,$provider]);
        $first=strtotime($oldest['first_date']??'');
        $verified=[];
        if(in_array($provider,DirectOrderReconciliation::PROFILES,true)&&isset($state['connectionVersion'])){
            $check=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
                [DirectMarketplaceSyncAdapter::stateKey($company,$provider,'reconciliation')]);
            $reference=json_decode($check['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
            $comparison=$reference['comparison']??[];
            $start=strtotime($comparison['from']??'');
            $end=strtotime($comparison['through']??'');
            if($start&&$end&&$end>$start&&($comparison['total']??null)===0
                &&in_array($comparison['state']??null,['healthy','empty'],true)
                &&($reference['connectionVersion']??null)===$state['connectionVersion']
                &&($reference['lastThrough']??null)===$end
                &&(new DirectMarketplaceStore($db))->version($company,$provider)===$state['connectionVersion']){
                $since=$comparison['verifiedSince']??null;
                if(is_int($since)&&$since>0&&$since<=$start)$start=$since;
                $first=$first===false?$start:min($first,$start);
                $verified=['verifiedFrom'=>$start,'verifiedThrough'=>min($through,$end)];
            }
        }
        if($first===false||$first>$through)return [];
        if(in_array($provider,['teknosa','mediamarkt','ciceksepeti'],true)&&isset($verified['verifiedThrough'])){
            $verified['lineRefunds']=($provider!=='ciceksepeti');
        }
        if($provider==='amazontr')$verified['refundLedger']=AmazonRefundLedger::load($db,$company,$state['connectionVersion']??null);
        return ['startDate'=>gmdate('c',$first),'watermark'=>gmdate('c',$through),'refundsVerified'=>false]+$verified;
    }

    /** A successful creation scan establishes coverage up to its cutoff, not a refund amount. */
    public static function verified(array $state,string $from,string $to):bool
    {
        if(!isset($state['verifiedFrom'],$state['verifiedThrough']))return false;
        $zone=new \DateTimeZone('Europe/Istanbul');
        $start=new \DateTimeImmutable($from.' 00:00:00',$zone);
        $end=new \DateTimeImmutable($to.' 23:59:59',$zone);
        $through=$state['verifiedThrough'];
        return $state['verifiedFrom']<=$start->getTimestamp()&&$through>=$start->getTimestamp()
            &&($through>=$end->getTimestamp()||($to===(new \DateTimeImmutable('now',$zone))->format('Y-m-d')
                &&$through>=time()-DirectOrderReconciliation::INTERVAL-3600));
    }

    public static function refundEntry(array $state,array $entry):array
    {
        if(!isset($state['refundLedger']))return $entry;
        $same=$entry['order']===$entry['source'];
        $entry['source']=AmazonRefundLedger::apply($state,$entry['source']);
        $entry['order']=$same?$entry['source']:AmazonRefundLedger::apply($state,$entry['order']);
        return $entry;
    }

    public static function includeVerifiedHistory(array $state,?array $history):array
    {
        if(!empty($state['lineRefunds'])&&($history['refundsVerified']??false)===true
            &&empty($history['unverifiedOrderTimes'])&&$history['untilExclusive']->getTimestamp()>=$state['verifiedFrom']){
            $state['verifiedFrom']=min($state['verifiedFrom'],$history['from']->getTimestamp());
        }
        return $state;
    }

    public static function refundsVerified(array $state,string $from,string $to):bool
    {
        if(isset($state['lineRefunds'])){
            if($state['verifiedThrough']<time()-DirectOrderReconciliation::INTERVAL-3600)return false;
            // Nonempty periods also require non-null values on every order in period().
            return self::verified($state,$from,$to);
        }
        return isset($state['refundLedger'])&&AmazonRefundLedger::verified($state,$from,$to);
    }

    public static function period(array $period,array $state=[]):array
    {
        $dated=isset($period['from'],$period['to']);
        $unknownEmpty=!$period['orders']&&(!$dated||!self::verified($state,$period['from'],$period['to']));
        if(!$dated||$unknownEmpty||!empty($period['partial'])||!self::refundsVerified($state,$period['from'],$period['to'])||!isset($period['returnCents'])){
            $period['returnedOrders']=null;
            $period['returnCents']=null;
            $period['amountCents']=null;
        }
        if($unknownEmpty){
            foreach([...array_keys(TurnoverAmounts::ZERO),...array_keys(SourceSalesAmounts::ZERO),'grossCents','cancelCents','salesCents'] as $key)$period[$key]=null;
        }
        if(isset($period['previous']))$period['previous']=self::period($period['previous'],$state);
        return $period;
    }

    private static function dateSql(Database $db):string
    {
        return $db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.createdAt'))":"JSON_EXTRACT(payload,'$.createdAt')";
    }

    public static function rows(Database $db,int $company,string $provider,string $start,string $end):\Generator
    {
        $date=self::dateSql($db);
        $rows=$db->run("SELECT payload FROM recent_orders WHERE company_id=? AND provider=? AND SUBSTR($date,1,10) BETWEEN ? AND ?",[$company,$provider,$start,$end]);
        foreach($rows as $row){
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            yield ['payload'=>json_encode(self::project($order,$provider),JSON_THROW_ON_ERROR)];
        }
    }

    private static function project(array $order,string $provider):array
    {
        if(in_array($provider,['teknosa','mediamarkt'],true)&&isset($order['miraklSale']))return $order['miraklSale'];
        $cancelled=['REFUSED','CANCELED','CANCELLED'];
        $whole=in_array($order['state'],$cancelled,true);
        $gross=$order['grossCents']??null;
        $partial=false;
        $returned=[];
        foreach($order['stockReturns']??[] as $claim){
            $id=$claim['line'];
            $returned[$id]=($returned[$id]??0)+$claim['quantity'];
        }
        $products=[];
        foreach($order['products']??[] as $line){
            $id=$line['lineId'];
            $status=$order['directLineStates'][$id]??$order['state'];
            $cancel=$whole||in_array($status,$cancelled,true);
            $partial=$partial||$cancel||$status==='MIXED';
            $qty=$line['quantity'];
            $refund=$status==='RETURNED'?$qty:($returned[$id]??0);
            $products[]=[
                'sku'=>$line['sku']??'','title'=>$line['title']??'','lineId'=>$id,'quantity'=>$qty,
                'cancelledQuantity'=>$cancel?$qty:($status==='MIXED'?null:0),
                'netQuantity'=>$cancel?0:($status==='MIXED'||$refund>$qty?null:$qty-$refund),
                'grossCents'=>null,'cancelCents'=>$cancel||$status==='MIXED'?null:0,'returnCents'=>null,'netCents'=>null,
            ];
        }
        $sale=[
            'externalId'=>$order['externalId'],'createdAt'=>$order['createdAt'],'state'=>$order['state'],'orders'=>1,
            'grossCents'=>$gross,'cancelCents'=>$whole?$gross:($partial||$order['state']==='MIXED'?null:0),'returnCents'=>null,
        ];
        // Remaining sales are verified separately from the original checkout amount.
        if($provider==='amazontr'&&$order['state']==='CANCELED'&&($order['amazonRemainingCents']??null)===0){
            $sale['amazonRemainingCents']=0;
        }
        if($products)$sale['products']=$products;
        return $sale;
    }
}

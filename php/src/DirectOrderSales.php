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
        if($first===false||$first>$through)return [];
        return ['startDate'=>gmdate('c',$first),'watermark'=>gmdate('c',$through),'refundsVerified'=>false];
    }

    /** No checkout, discount or refund evidence exists for days absent from an update feed. */
    public static function period(array $period):array
    {
        $period['returnedOrders']=null;
        $period['returnCents']=null;
        $period['amountCents']=null;
        if(!$period['orders']){
            foreach([...array_keys(TurnoverAmounts::ZERO),...array_keys(SourceSalesAmounts::ZERO),'grossCents','cancelCents','salesCents'] as $key)$period[$key]=null;
        }
        if(isset($period['previous']))$period['previous']=self::period($period['previous']);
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
            yield ['payload'=>json_encode(self::project($order),JSON_THROW_ON_ERROR)];
        }
    }

    private static function project(array $order):array
    {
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
        if($products)$sale['products']=$products;
        return $sale;
    }
}

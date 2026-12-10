<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyRead
{
    public function __construct(private string $location,private \Closure $graphql){}
    private function location():string{return 'gid://shopify/Location/'.$this->location;}

    public function verify():bool
    {
        $data=($this->graphql)('query($id:ID!){location(id:$id){id isActive} orders(first:1){nodes{id}} productVariants(first:1){nodes{inventoryItem{id}}}}',['id'=>$this->location()]);
        return ($data['location']['id']??null)===$this->location() && ($data['location']['isActive']??false)===true;
    }

    public function catalog(?string $cursor):array
    {
        $data=($this->graphql)('query($after:String,$id:ID!){shop{currencyCode} productVariants(first:50,after:$after){
            pageInfo{hasNextPage endCursor} nodes{id displayName sku barcode price inventoryItem{inventoryLevel(locationId:$id){quantities(names:["available"]){quantity}}}}}}',
            ['after'=>$cursor,'id'=>$this->location()]);
        return $data['productVariants']+['currency'=>$data['shop']['currencyCode']];
    }

    public function orders(?string $cursor,string $start,string $end):array
    {
        $fields='pageInfo{hasNextPage endCursor} nodes{id sku title quantity}';
        $data=($this->graphql)('query($after:String,$filter:String!){orders(first:10,after:$after,query:$filter,sortKey:UPDATED_AT){
            pageInfo{hasNextPage endCursor} nodes{id createdAt cancelledAt displayFulfillmentStatus currentTotalPriceSet{shopMoney{amount currencyCode}}
            lineItems(first:50){'.$fields.'}}}}',['after'=>$cursor,'filter'=>"updated_at:>='$start' AND updated_at:<='$end'"]);
        $orders=$data['orders'];
        foreach($orders['nodes'] as &$row){
            $lines=$row['lineItems'];
            $seen=[];
            while(($next=self::next($lines))!==null){
                if(isset($seen[$next]))throw new SyncFailure(502);
                $seen[$next]=true;
                $page=($this->graphql)('query($id:ID!,$after:String!){order(id:$id){lineItems(first:250,after:$after){'.$fields.'}}}',
                    ['id'=>$row['id'],'after'=>$next]);
                $lines=$page['order']['lineItems'];
                array_push($row['lineItems']['nodes'],...$lines['nodes']);
            }
        }
        return $orders;
    }

    public static function next(array $connection):?string
    {
        $info=$connection['pageInfo']??[];
        if(($info['hasNextPage']??null)===false)return null;
        if(($info['hasNextPage']??null)!==true || !is_string($info['endCursor']??null) || $info['endCursor']==='')throw new SyncFailure(502);
        return $info['endCursor'];
    }
}

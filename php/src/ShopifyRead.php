<?php
declare(strict_types=1);
namespace Omnigo;

final class ShopifyRead
{
    public function __construct(private string $location,private \Closure $graphql){}
    private function location():string{return 'gid://shopify/Location/'.$this->location;}

    public function verify():bool
    {
        $data=($this->graphql)('{orders(first:1){nodes{id}}}',[]);
        $orders=$data['orders']['nodes']??null;
        return is_array($orders)&&array_is_list($orders);
    }

    /** Read-only product list. Never feed store totals into location-specific stock transfers. */
    public function workspaceProducts(?string $cursor,string $search):array
    {
        return $this->productPage($cursor,$search,false);
    }

    /** Advance one scoped page. Only fingerprints, progress and completion evidence survive a call. */
    public function scanProducts(array $state):array
    {
        $page=$this->productPage($state['cursor']??null,'',true);
        $seen=$state['catalogDraftKeys']??[];
        foreach($page['identities'] as $id){
            $key=substr(hash('sha256',$id),0,32);
            if(isset($seen[$key]))throw new SyncFailure(409);
            $seen[$key]=true;
        }
        $next=$page['next'];
        if(count($seen)>25000||($next!==null&&count($seen)>=25000))throw new SyncFailure(422,3600);
        $draft=isset($state['cursor'])?($state['locationDraft']??['status'=>'unverified']):null;
        if($draft===null||($draft['status']??null)==='checked'){
            $draft=$this->locationCheck($page['identities'],$page['scopes'],$draft);
        }
        unset($state['pageRecovery']);
        if($next!==null){
            $state['page']=($state['page']??0)+1;
            $state['cursor']=$next;
            $state['catalogDraftKeys']=$seen;
            $state['locationDraft']=$draft;
            $state['catalogStartedAt']??=time();
        }else{
            unset($state['locationDraft'],$draft['key']);
            $state['locationCheck']=$draft;
            $state['catalogCount']=count($seen);
            $state['lastCompletedAt']=gmdate('c');
            unset($state['page'],$state['cursor'],$state['catalogDraftKeys'],$state['catalogStartedAt']);
        }
        return $state;
    }

    /** Compare availability by variant. Never select an arbitrary warehouse or persist its ID. */
    private function locationCheck(array $ids,array $scopes,?array $draft):array
    {
        $unavailable=['status'=>'unverified'];
        if(!array_intersect(['read_inventory','write_inventory'],$scopes))return ['status'=>'no_scope'];
        if(!$ids)return $draft??$unavailable;
        try{
            $data=($this->graphql)('query($ids:[ID!]!){
            locations(first:2){nodes{id isActive fulfillsOnlineOrders} pageInfo{hasNextPage}}
            nodes(ids:$ids){... on ProductVariant{id inventoryQuantity inventoryItem{
                tracked inventoryLevels(first:2){pageInfo{hasNextPage} nodes{location{id} quantities(names:["available"]){name quantity}}}
            }}}
        }',compact('ids'));
        }catch(SyncFailure $error){
            // The optional check must not invalidate an otherwise complete catalogue page.
            return $unavailable;
        }
        $locations=$data['locations']??[];
        $nodes=$locations['nodes']??null;
        if(!is_array($nodes)||($locations['pageInfo']['hasNextPage']??null)!==false)return $unavailable;
        if(count($nodes)!==1)return ['status'=>'ambiguous'];
        $location=$nodes[0]??[];
        $id=$location['id']??null;
        if(!is_string($id)||!preg_match('~^gid://shopify/Location/[1-9][0-9]*$~D',$id)
            ||($location['isActive']??null)!==true||($location['fulfillsOnlineOrders']??null)!==true)return $unavailable;
        $key=hash('sha256',$id);
        $draft??=['status'=>'checked','key'=>$key,'matched'=>0,'different'=>0,'unknown'=>0];
        if(($draft['key']??null)!==$key)return $unavailable;
        $rows=$data['nodes']??null;
        if(!is_array($rows)||count($rows)!==count($ids))return $unavailable;
        foreach($ids as $i=>$expected){
            $row=$rows[$i]??[];
            if(($row['id']??null)!==$expected)return $unavailable;
            $item=$row['inventoryItem']??[];
            $levels=$item['inventoryLevels']??[];
            $level=$levels['nodes'][0]??[];
            $amount=$level['quantities'][0]??[];
            if(($item['tracked']??null)!==true||!is_int($row['inventoryQuantity']??null)
                ||($levels['pageInfo']['hasNextPage']??null)!==false||!is_array($levels['nodes']??null)
                ||count($levels['nodes'])!==1||($level['location']['id']??null)!==$id
                ||($amount['name']??null)!=='available'||!is_int($amount['quantity']??null)){
                ++$draft['unknown'];
                continue;
            }
            ++$draft[$row['inventoryQuantity']===$amount['quantity']?'matched':'different'];
        }
        return $draft;
    }

    private function productPage(?string $cursor,string $search,bool $scan):array
    {
        $term=addcslashes($search,"\\\"");
        $filter=$term===''?null:'sku:"'.$term.'" OR barcode:"'.$term.'" OR "'.$term.'"';
        $access=$scan?'currentAppInstallation{accessScopes{handle}}':'';
        $data=($this->graphql)('query($after:String,$filter:String){'.$access.'
            shop{currencyCode} productVariants(first:50,after:$after,query:$filter){
                pageInfo{hasNextPage endCursor} nodes{id displayName sku barcode price inventoryQuantity inventoryItem{tracked} product{status}}
            }}',['after'=>$cursor,'filter'=>$filter]);
        $page=$data['productVariants']??[];
        $currency=$data['shop']['currencyCode']??'';
        if(!is_array($page['nodes']??null)||!array_is_list($page['nodes'])||!is_string($currency)
            ||!preg_match('/^[A-Z]{3}$/D',$currency))throw new SyncFailure(502);
        $next=self::next($page);
        if($next!==null&&($next===$cursor||strlen($next)>2048||!$page['nodes']))throw new SyncFailure($scan?409:502);
        $items=[];$identities=[];
        foreach($page['nodes'] as $variant){
            if(!is_string($variant['displayName']??null))throw new SyncFailure(502);
            // A variant with inventory tracking off has no usable stock count, even when Shopify returns zero.
            $quantity=($variant['inventoryItem']['tracked']??null)===true?($variant['inventoryQuantity']??null):null;
            if($quantity!==null&&!is_int($quantity))throw new SyncFailure(502);
            if($scan){
                $id=$variant['id']??null;
                if(!is_string($id)||!preg_match('~^gid://shopify/ProductVariant/[1-9][0-9]*$~D',$id)
                    ||!is_bool($variant['inventoryItem']['tracked']??null)
                    ||($variant['inventoryItem']['tracked']&&$quantity===null))throw new SyncFailure(502);
                $identities[]=$id;
                continue;
            }
            $items[]=['name'=>$variant['displayName'],'sku'=>$variant['sku']??'','barcode'=>$variant['barcode']??'',
                'price'=>$variant['price']??null,'quantity'=>$quantity,'status'=>$variant['product']['status']??null];
        }
        if($scan)return ['identities'=>$identities,'next'=>$next,
            'scopes'=>array_column($data['currentAppInstallation']['accessScopes']??[],'handle')];
        return ['items'=>$items,'currency'=>$currency,'next'=>$next];
    }

    public function catalog(?string $cursor):array
    {
        $data=($this->graphql)('query($after:String,$id:ID!){shop{currencyCode} currentAppInstallation{accessScopes{handle}} productVariants(first:50,after:$after){
            pageInfo{hasNextPage endCursor} nodes{id displayName sku barcode price product{status onlineStoreUrl} inventoryItem{inventoryLevel(locationId:$id){quantities(names:["available"]){quantity}}}}}}',
            ['after'=>$cursor,'id'=>$this->location()]);
        $scopes=array_column($data['currentAppInstallation']['accessScopes']??[],'handle');
        return $data['productVariants']+['currency'=>$data['shop']['currencyCode'],
            'writeAccess'=>!array_diff(['write_products','write_inventory'],$scopes)];
    }

    public function orders(?string $cursor,string $start,string $end,bool $byCreation=false):array
    {
        $date=$byCreation?'created_at':'updated_at';
        $sort=$byCreation?'CREATED_AT':'UPDATED_AT';
        $fields='pageInfo{hasNextPage endCursor} nodes{id sku title quantity}';
        $data=($this->graphql)('query($after:String,$filter:String!){orders(first:10,after:$after,query:$filter,sortKey:'.$sort.'){
            pageInfo{hasNextPage endCursor} nodes{id name test totalReceivedSet{shopMoney{amount currencyCode}} totalRefundedSet{shopMoney{amount currencyCode}} createdAt cancelledAt displayFulfillmentStatus currentTotalPriceSet{shopMoney{amount currencyCode}}
            lineItems(first:50){'.$fields.'}}}}',['after'=>$cursor,'filter'=>"{$date}:>='$start' AND {$date}:<='$end'"]);
        $orders=$data['orders'];
        if(!is_array($orders['nodes']??null)||!array_is_list($orders['nodes']))throw new SyncFailure(502);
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

    public function finance(?string $cursor,string $start,string $end):array
    {
        $data=($this->graphql)('query($after:String,$filter:String!){
            orders(first:5,after:$after,query:$filter,sortKey:UPDATED_AT){
                pageInfo{hasNextPage endCursor}
                nodes{id test transactions(first:100){id kind status test processedAt amountSet{shopMoney{amount currencyCode}}}}
            }
        }',['after'=>$cursor,'filter'=>"updated_at:>='$start' AND updated_at:<='$end'"]);
        if(!is_array($data['orders']??null))throw new SyncFailure(502);
        return $data['orders'];
    }

    private const LINE_FIELDS='pageInfo{hasNextPage endCursor}
        nodes{id quantity returnReason returnReasonNote customerNote
            ... on ReturnLineItem {fulfillmentLineItem{lineItem{sku title}}}}';

    private const RETURN_FIELDS='pageInfo{hasNextPage endCursor}
        nodes{id status createdAt returnLineItems(first:5){'.self::LINE_FIELDS.'}}';

    private function collect(array $connection,string $parent,string $field,string $id,string $selection):array
    {
        $items=$seen=[];
        while(true){
            $nodes=$connection['nodes']??null;
            if(!is_array($nodes)||!array_is_list($nodes))throw new SyncFailure(502);
            foreach($nodes as $node){
                if(!is_string($node['id']??null)||$node['id']===''||isset($items[$node['id']]))throw new SyncFailure(502);
                $items[$node['id']]=$node;
            }
            $after=self::next($connection);
            if($after===null)return array_values($items);
            if(!$nodes||isset($seen[$after])||count($items)>=10000)throw new SyncFailure(502);
            $seen[$after]=true;
            $data=($this->graphql)('query($id:ID!,$after:String!){'.$parent.'(id:$id){id '.$field.'(first:10,after:$after){'.$selection.'}}}',compact('id','after'));
            if(($data[$parent]['id']??null)!==$id)throw new SyncFailure(502);
            $connection=$data[$parent][$field]??[];
        }
    }

    public function requests(?string $cursor,string $start,string $end):array
    {
        $installation=($this->graphql)('{currentAppInstallation{accessScopes{handle}}}',[]);
        $scopes=$installation['currentAppInstallation']['accessScopes']??null;
        if(!is_array($scopes))throw new SyncFailure(502);
        $details=in_array('read_returns',array_column($scopes,'handle'),true);
        $fields=$details?'returns(first:2){'.self::RETURN_FIELDS.'}':'';
        $data=($this->graphql)('query($after:String,$filter:String!){
            orders(first:'.($details?10:50).',after:$after,query:$filter,sortKey:UPDATED_AT){
                pageInfo{hasNextPage endCursor}
                nodes{id name test cancelledAt updatedAt returnStatus '.$fields.'}
            }
        }',['after'=>$cursor,'filter'=>"updated_at:>='$start' AND updated_at:<='$end'"]);
        if(!is_array($data['orders']['nodes']??null))throw new SyncFailure(502);
        $data['orders']['returnDetails']=$details;
        if($details)foreach($data['orders']['nodes'] as $index=>$order){
            if(($order['test']??null)!==false)continue;
            $returns=$this->collect($order['returns']??[],'order','returns',$order['id'],self::RETURN_FIELDS);
            foreach($returns as $key=>$return){
                $returns[$key]['lines']=$this->collect($return['returnLineItems']??[],'return','returnLineItems',$return['id'],self::LINE_FIELDS);
                unset($returns[$key]['returnLineItems']);
            }
            $data['orders']['nodes'][$index]['returns']=$returns;
        }
        return $data['orders'];
    }

    public static function next(array $connection):?string
    {
        $info=$connection['pageInfo']??[];
        if(($info['hasNextPage']??null)===false)return null;
        if(($info['hasNextPage']??null)!==true || !is_string($info['endCursor']??null) || $info['endCursor']==='')throw new SyncFailure(502);
        return $info['endCursor'];
    }
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DeliveryCipher,DeliverySchema,DirectMarketplaceHealth,DirectMarketplacePages,DirectMarketplaceReadClient,
    DirectMarketplaceServicePage,DirectMarketplaceSyncAdapter,FinanceSchema,RecentOrderSchema,Repository,
    SalesDecisionEvidence,SalesPolicy,ShopifySales};

function decisionCheck(bool $ok,string $case):void
{
    if(!$ok)throw new RuntimeException($case);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
RecentOrderSchema::install($db);
FinanceSchema::install($db);
$repo=new Repository($db);
$company=$repo->createCompany('Test',[]);
$other=$repo->createCompany('Other',[]);
$cipher=DeliveryCipher::withKey(random_bytes(32));
$at='2026-12-31T21:00:00Z';
$line=['lineId'=>'A','quantity'=>1,'cancelledQuantity'=>1,'shippingState'=>'cancelled','grossCents'=>105,'cancelCents'=>105,'returnCents'=>0];
$source=['externalId'=>'example','createdAt'=>$at,'orders'=>1,'state'=>'CANCELED','grossCents'=>105,'cancelCents'=>105,'returnCents'=>0,'products'=>[$line]];
$zero=['customer'=>0,'panel'=>0,'platform'=>0,'lines'=>[]];
$reader=static fn(string $provider,?array $receipts=[],int $owner=1)=>new SalesDecisionEvidence($db,$owner,$provider,$cipher,$receipts);
$hb=$source;
$hb['grossCents']=$hb['cancelCents']=315;
$hb['products']=[];
foreach(['CancelledByMerchant','CancelledByCustomer','CancelledBySap'] as $i=>$status){
    $hb['products'][]=['lineId'=>'L'.$i,'sourceStatus'=>$status]+$line;
}
$split=$reader('hepsiburada')->classify($hb);
decisionCheck($split['customer']===105&&$split['panel']===0&&$split['platform']===105
    &&$split['lines']===[1=>['customer'=>105,'panel'=>0]],'HB buyer cancellation only');
$hb['products'][1]['lineId']='L0';
decisionCheck($reader('hepsiburada')->classify($hb)===$zero,'Duplicate lines');
$stamp=static fn(string $provider,string $key):string=>hash('sha256',json_encode([$company,$provider,'example',strtotime($at),$key,1,105],JSON_THROW_ON_ERROR));
$proof=[$stamp('trendyol','A')=>'CUSTOMER',$stamp('n11','')=>'SELLER',$stamp('idefix','A')=>'CUSTOMER'];
decisionCheck($reader('n11',$proof)->classify($source)===$zero,'No automatic seller deduction');
$proof[$stamp('n11','')]='CUSTOMER';
decisionCheck($reader('n11',$proof)->classify($source)['customer']===105&&$reader('n11',$proof,$other)->classify($source)===$zero,'n11 scope');
decisionCheck($reader('idefix')->classify($source)===$zero&&$reader('idefix',$proof)->classify($source)['customer']===105,'Idefix needs an actor');
$trend=$source;
$trend['products'][0]['cancelledBy']='SELLER';
decisionCheck($reader('trendyol')->classify($trend)===$zero&&$reader('trendyol',$proof)->classify($trend)===$zero,'Conflicting proof');
$trend['products'][0]['cancelledBy']='CUSTOMER';
decisionCheck($reader('trendyol')->classify($trend)===$zero&&$reader('trendyol',$proof)->classify($trend)['customer']===105,'Only a verified request');
$trend['createdAt']='2026-12-31T20:59:59Z';
decisionCheck($reader('trendyol')->classify($trend)===$zero,'Istanbul boundary');
$trend['createdAt']=$at;
$trend['products'][0]['shippingState']='undelivered';
decisionCheck($reader('trendyol')->classify($trend)===$zero,'Undelivered order');
$pazarama=$source;
$id=$pazarama['externalId']='11111111-1111-1111-1111-111111111111';
$key=$pazarama['products'][0]['lineId']='22222222-2222-2222-2222-222222222222';
foreach([$company=>6,$other=>13] as $owner=>$status){
    $delivery=['provider'=>'Pazarama','externalId'=>$id,'createdAt'=>'2027-01-01 00:00','cancellationRequestHistory'=>[$key],
        'details'=>['products'=>[['lineId'=>$key,'quantity'=>1,'cancelledQuantity'=>1,'status'=>$status]]]];
    $db->run('INSERT INTO delivery_orders(company_id,provider,external_id,city,active,payload,source_hash,updated) VALUES(?,?,?,?,?,?,?,?)',
        [$owner,'Pazarama',$id,'Test',0,$cipher->seal($owner,'order:Pazarama:'.$id,$delivery),'fixture',$at]);
}
decisionCheck($reader('pazarama')->classify($pazarama)['customer']===105&&$reader('pazarama',[],$other)->classify($pazarama)===$zero,'Pazarama request and final outcome');
$pazarama['createdAt']='2027-01-02T00:00:00+03:00';
decisionCheck($reader('pazarama')->classify($pazarama)===$zero,'Mismatched order date');
$orders=[];
foreach([['MERCHANT','BUYER'],['MERCHANT',null],['AMAZON',null],[null,'BUYER'],['BAD',null],['MERCHANT','AMAZON'],['BUYER',null]] as $i=>[$actor,$requester]){
    $orders[]=['orderId'=>'order'.$i,'salesChannel'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY],
        'orderItems'=>[['orderItemId'=>'A','cancellation'=>['cancellationExecution'=>['cancelledBy'=>$actor],
            'cancellationRequest'=>['requester'=>$requester]]]]];
}
$items=DirectMarketplaceServicePage::parse('amazontr','requests',compact('orders'),0)['items'];
decisionCheck(!str_contains(json_encode($items,JSON_THROW_ON_ERROR),'BAD'),'Allowlist');
$state=['connectionVersion'=>1,'lastCompletedAt'=>$at,'requests'=>compact('items')+['from'=>$at,'through'=>$at]];
$db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0), (?,?,1,0)',
    ['direct_marketplace:1:amazontr','{}',DirectMarketplaceSyncAdapter::stateKey($company,'amazontr','requests'),json_encode($state,JSON_THROW_ON_ERROR)]);
$saveClaims=static function(string $provider,array $items)use($db,$company):void{
    $state=['returnRequests'=>compact('items')];
    if($provider==='hepsiburada')$state=['financial'=>$state];
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,'sync_'.$provider,json_encode($state,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$refund=$source;
$refund['state']='RETURNED';
$refund['cancelCents']=$refund['products'][0]['cancelCents']=$refund['products'][0]['cancelledQuantity']=$refund['products'][0]['netQuantity']=0;
$refund['returnCents']=$refund['products'][0]['returnCents']=105;
$refund['products'][0]['shippingState']='returned';
$claim=['id'=>'request','claimType'=>'Return','orderNumber'=>'example','lineId'=>'A','quantity'=>1,'orderedAt'=>$at,'amountCents'=>105,'status'=>'Refunded'];
$saveClaims('hepsiburada',[$claim,$claim,['id'=>'2','lineId'=>'B','claimType'=>'UndeliveredProduct']+$claim,
    ['id'=>'3','lineId'=>'C','status'=>'Accepted']+$claim,['id'=>'4','lineId'=>'D','claimType'=>'MissingInvoice']+$claim,
    ['id'=>'5','lineId'=>'E']+$claim,['id'=>'5','lineId'=>'E','status'=>'Rejected']+$claim]);
$saveClaims('n11',[['status'=>'APPROVED','orderLineId'=>'A']+$claim,['id'=>'manual','status'=>'MANUAL_REFUND','orderLineId'=>'B']+$claim]);
$saveClaims('idefix',[['status'=>'approved','claimId'=>'claim']+$claim]);
$saveClaims('pazarama',[['status'=>'10','recordType'=>'order_line']+$claim]);
$saveClaims('koctas',[['status'=>'CLOSED','claimId'=>'claim','compliant'=>true]+$claim]);
$saveClaims('pttavm',[['status'=>'iade']+$claim]);
$newRequest=['id'=>'supplement:B','lineId'=>'B','claimId'=>'supplement','createdAt'=>'2027-01-01T06:00:00Z',
    'status'=>'CLOSED','compliant'=>true]+$claim;
$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,'integration_koctas','{}',$at]);
$connection=$db->insertId().':1';
$newEntries=['supplement:B'=>['claim'=>$newRequest,'connection'=>$connection,'at'=>strtotime($at)],
    'supplement:C'=>['claim'=>['id'=>'supplement:C','lineId'=>'C']+$newRequest,'connection'=>'old','at'=>strtotime($at)]];
$db->run('INSERT INTO finance_sync(company_id,provider,payload) VALUES(?,?,?)',
    [$company,'new_ret_koctas',json_encode(['entries'=>$newEntries],JSON_THROW_ON_ERROR)]);
$preference=static function(string $key,array $data)use($db):void{
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,0)',
        [$key,json_encode($data,JSON_THROW_ON_ERROR)]);
};
$preference('direct_marketplace:'.$company.':mediamarkt',[]);
$mirakl=DirectMarketplaceServicePage::parse('mediamarkt','requests',['data'=>[
    ['id'=>'request','order_id'=>'example','state'=>'CLOSED','date_created'=>'2027-01-01T12:00:00Z',
        'return_lines'=>[['order_line_id'=>'A','quantity'=>1]]],
    ['id'=>'pending','order_id'=>'example','state'=>'RECEIVED','date_created'=>'2027-01-01T12:00:00Z',
        'return_lines'=>[['order_line_id'=>'B','quantity'=>1]]],
    ['id'=>'prior','order_id'=>'example','state'=>'CLOSED','date_created'=>'2026-12-31T12:00:00Z',
        'return_lines'=>[['order_line_id'=>'C','quantity'=>1]]],
]],0);
$preference(DirectMarketplaceSyncAdapter::stateKey($company,'mediamarkt','requests'),
    ['connectionVersion'=>1,'lastCompletedAt'=>$at,'requests'=>['items'=>$mirakl['items']]]);
$preference('direct_marketplace:'.$other.':shopify',[]);
$preference(DirectMarketplaceSyncAdapter::stateKey($other,'shopify','orders'),
    ['connectionVersion'=>1,'lastThrough'=>strtotime('2027-01-02T01:00:00Z')]);
$shopifyClaims=[];
$shopifySales=[];
$pageInfo=['hasNextPage'=>false];
$money=['shopMoney'=>['amount'=>'1.05','currencyCode'=>'TRY']];
foreach(['ok','status','sku','quantity','pending','duplicate','duplicate','test','partial','early','cancel'] as $i=>$case){
    $order=['id'=>'gid://shopify/Order/'.($i+1),'name'=>'#'.$case,'test'=>$case==='test','createdAt'=>$at,
        'updatedAt'=>'2027-01-01T11:00:00Z','cancelledAt'=>$case==='cancel'?$at:null,'displayFulfillmentStatus'=>'FULFILLED',
        'totalReceivedSet'=>$money,'totalRefundedSet'=>$case==='partial'?['shopMoney'=>['amount'=>'0.10','currencyCode'=>'TRY']]:$money,
        'lineItems'=>['nodes'=>[['id'=>'L1','sku'=>'A','title'=>'Product','quantity'=>1]]]];
    $mapped=DirectMarketplacePages::orders('shopify',['nodes'=>[$order],'pageInfo'=>$pageInfo],0)['items'][0];
    $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
        [$other,'shopify',$mapped['externalId'],json_encode($mapped,JSON_THROW_ON_ERROR),$at]);
    $shopifySales[$case]=$mapped['externalId'];
    $shopifyClaims[]=$order+['returnStatus'=>'RETURNED','returns'=>[['id'=>'gid://shopify/Return/'.$i,
        'status'=>$case==='pending'?'OPEN':'CLOSED','createdAt'=>$case==='early'?'2026-12-01T00:00:00Z':'2027-01-01T10:00:00Z',
        'lines'=>$case==='status'?[]:[['id'=>'gid://shopify/ReturnLineItem/'.$i,'quantity'=>$case==='quantity'?2:1,
            'fulfillmentLineItem'=>['lineItem'=>['sku'=>$case==='sku'?'B':'A']]]]]]];
}
$shopifyPage=DirectMarketplaceServicePage::parse('shopify','requests',['nodes'=>$shopifyClaims,'pageInfo'=>$pageInfo,'returnDetails'=>true],0);
$preference(DirectMarketplaceSyncAdapter::stateKey($other,'shopify','requests'),[
    'connectionVersion'=>1,'lastCompletedAt'=>'2027-01-02T01:00:00Z',
    'requests'=>['items'=>$shopifyPage['items'],'returnDetails'=>true,'through'=>'2027-01-02T00:00:00Z']]);
$db->pdo->exec('PRAGMA query_only=ON');
$accepted=['returned'=>105,'lines'=>[0=>105]];
$none=['returned'=>0,'lines'=>[]];
foreach(['hepsiburada','n11','idefix','koctas'] as $provider){
    decisionCheck($reader($provider)->refunds($refund)===$accepted,$provider.' verified claim');
    decisionCheck($reader($provider,[],$other)->refunds($refund)===$none,$provider.' company scope');
}
foreach(['pttavm','pazarama','amazontr','shopify','teknosa','trendyol','ciceksepeti'] as $provider){
    decisionCheck($reader($provider)->refunds($refund)===$none,$provider.' no qualifying request');
}
$paid=$refund;
$paid['products'][0]['netQuantity']=null;
foreach(['koctas','mediamarkt'] as $provider){
    $proofReader=$reader($provider);
    decisionCheck($proofReader->refunds($paid)===$accepted,$provider.' paid full amount with exact requested quantity');
    $partial=$paid;
    $partial['products'][0]['returnCents']=$partial['returnCents']=85;
    decisionCheck($proofReader->refunds($partial)===$none,$provider.' no partial quantity inference');
    $different=$paid;
    $different['products'][0]['lineId']='B';
    decisionCheck($proofReader->refunds($different)===($provider==='koctas'?$accepted:$none),$provider.' catch-up or pending');
    $different['products'][0]['lineId']='C';
    decisionCheck($proofReader->refunds($different)===$none,$provider.' old connection or impossible timing');
}
foreach(['pttavm','koctas','mediamarkt','teknosa','shopify'] as $provider){
    decisionCheck($reader($provider)->classify($source)===$zero,$provider.' status without cancellation request');
}
$shopReader=$reader('shopify',[],$other);
$sales=[];
foreach(ShopifySales::rows($db,$other,'2026-12-31','2027-01-02') as $row){
    $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
    $sales[$order['externalId']]=$order;
}
decisionCheck(!isset($sales[$shopifySales['test']]),'Shopify test orders excluded');
foreach($sales as $id=>$order){
    $valid=$id===$shopifySales['ok'];
    decisionCheck($shopReader->refunds($order)===['returned'=>$valid?105:0,'lines'=>[]],'Shopify claim '.$id);
    $projected=(new SalesPolicy($db,$other,'shopify',false))->apply(['source'=>$order,'order'=>$order]);
    decisionCheck($projected['order']['netCents']===($valid?0:105),'Shopify amount '.$id);
}
$original=$sales[$shopifySales['ok']];
decisionCheck($reader('shopify')->refunds($original)===$none,'Shopify store isolation');
decisionCheck($shopReader->refunds(['createdAt'=>'2026-12-31T20:59:59Z']+$original)===$none,'Shopify period boundary');
decisionCheck($shopReader->refunds(['grossCents'=>204,'returnCents'=>204]+$original)===$none,'Shopify amount mismatch');
$hbClaims=$reader('hepsiburada');
foreach(['B','C','D','E','F'] as $key){
    $refund['products'][0]['lineId']=$key;
    decisionCheck($hbClaims->refunds($refund)===$none,'Rejected claim '.$key);
}
$refund['products'][0]['lineId']='B';
decisionCheck($reader('n11')->refunds($refund)===$none,'Manual refund without approval');
decisionCheck(!str_contains(json_encode(DirectMarketplaceHealth::requestSnapshot($db,$company,'amazontr'),JSON_THROW_ON_ERROR),'_decision'),'Server-only evidence');
$amazon=$reader('amazontr');
foreach(['customer',null,'platform',null,null,'customer',null] as $i=>$field){
    $source['externalId']='order'.$i;
    $decision=$amazon->classify($source);
    decisionCheck($decision['panel']===0&&($field===null?$decision===$zero:$decision[$field]===105),'Amazon decision '.$i);
}
echo "Sales decision evidence passed.\n";

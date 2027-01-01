<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DeliveryCipher,DeliverySchema,DirectMarketplaceHealth,DirectMarketplaceReadClient,
    DirectMarketplaceServicePage,DirectMarketplaceSyncAdapter,Repository,SalesDecisionEvidence};

function decisionCheck(bool $ok,string $case):void
{
    if(!$ok)throw new RuntimeException($case);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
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
$db->pdo->exec('PRAGMA query_only=ON');
$accepted=['returned'=>105,'lines'=>[0=>105]];
$none=['returned'=>0,'lines'=>[]];
foreach(['hepsiburada','n11','idefix','koctas'] as $provider){
    decisionCheck($reader($provider)->refunds($refund)===$accepted,$provider.' verified claim');
    decisionCheck($reader($provider,[],$other)->refunds($refund)===$none,$provider.' company scope');
}
foreach(['pttavm','pazarama','amazontr','shopify','mediamarkt','teknosa','trendyol','ciceksepeti'] as $provider){
    decisionCheck($reader($provider)->refunds($refund)===$none,$provider.' no qualifying request');
}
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

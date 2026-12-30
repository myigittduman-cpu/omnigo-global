<?php
declare(strict_types=1);
use Omnigo\{FiestaParasutCatalogPlan as Plan,CommerceFailure,CommerceInvoice};
require dirname(__DIR__).'/bootstrap.php';
function verifyPlan(bool $ok):void{if(!$ok)throw new RuntimeException('Fiesta projection failed.');}
function blockedPlan(Closure $fn):void{
    try{$fn();}catch(CommerceFailure){return;}
    throw new RuntimeException('Unsafe projection accepted.');
}
$old=[['product_key'=>'first','sku'=>'TEST-A','barcode'=>''],['product_key'=>'second','sku'=>'TEST-B','barcode'=>'']];
$locations=[['id'=>'7','archived'=>false,'name'=>'Ana Depo','primary'=>true],['id'=>'9','archived'=>false,'name'=>'Şube','primary'=>false]];
$products=[];
foreach(['TEST-A','TEST-C','FA113430046','TEST-D','TEST-E'] as $i=>$sku)
    $products[]=['id'=>(string)($i+11),'name'=>'Test','code'=>$sku,'barcode'=>'','tracked'=>true,'archived'=>false,'vat'=>20];
$pages=[['page'=>1,'pages'=>1,'total'=>5,'rows'=>$products]];
$reading=static fn(string $product,string $warehouse,int $quantity)=>compact('product','warehouse','quantity');
$levels=[11=>[$reading('11','9',29),$reading('11','7',5)],12=>[$reading('12','7',-1)],13=>[$reading('13','7',4)],
    14=>[$reading('14','9',8)],15=>[$reading('15','7',5),$reading('15','7',5)]];
$plan=Plan::plan($old,$pages,$locations,$levels);
$card=$plan['cards'][11];
verifyPlan(!$plan['canReview']&&$card['quantity']===5&&$card['key']==='first'&&$plan['archiveCandidates']===['second']);
foreach([12,13,14,15] as $id)verifyPlan($plan['cards'][$id]['quantity']===0);
blockedPlan(fn()=>Plan::plan($old,[],$locations,$levels));
blockedPlan(fn()=>Plan::plan($old,$pages,[$locations[1]],$levels));
blockedPlan(fn()=>Plan::plan($old,$pages,[...$locations,$locations[0]],$levels));
blockedPlan(fn()=>Plan::plan($old,[['total'=>6]+$pages[0]],$locations,$levels));
blockedPlan(fn()=>Plan::plan($old,$pages,$locations,[11=>[$reading('12','7',5)]]+$levels));
$conflict=Plan::plan([...$old,$old[0]],$pages,$locations,$levels);
verifyPlan(!$conflict['canReview']&&$conflict['issues'][11]==='ambiguous_identity');
$order=['externalId'=>'DEMO-100','createdAt'=>'2026-12-26','grossCents'=>240000,'products'=>[
    ['sku'=>'TEST-A','quantity'=>2,'grossCents'=>240000,'title'=>'Test']]];
$draft=CommerceInvoice::document($order,['contactId'=>'99','issueDate'=>'2026-12-27',
    'products'=>[$card['sku']=>['id'=>$card['id'],'vatRate'=>$card['vat']]]]);
$line=$draft['data']['relationships']['details']['data'][0];
verifyPlan($line['attributes']['quantity']===2&&$line['attributes']['unit_price']==='1000.0000');
$approval=['company'=>4,'actor'=>1,'invoice'=>'DEMO-1','sku'=>$card['sku'],'units'=>2,'order'=>$order['externalId']];
$doc=['company'=>4,'invoice'=>'DEMO-1','sku'=>$card['sku'],'units'=>$line['attributes']['quantity'],'warehouse'=>'7',
    'order'=>$draft['data']['attributes']['order_no'],'product'=>$line['relationships']['product']['data']['id'],
    'status'=>'finalized','cancelled'=>false,'returned'=>false];
$listings=[];
foreach(range(1,11) as $i)$listings[]=['company_id'=>4,'product_key'=>'first','provider'=>'channel'.$i,'listing_key'=>'demo'.$i];
$after=$reading('11','7',3);
$project=static fn(array $a,array $d,array $r)=>Plan::targets($card,$d,$a,$r,$listings);
$targets=$project($approval,$doc,$after);
verifyPlan(count($targets)===11&&array_unique(array_column($targets,'quantity'))===[3]);
verifyPlan(count($targets+$project($approval,$doc,$after))===11);
blockedPlan(fn()=>$project([],$doc,$after));
blockedPlan(fn()=>$project($approval,$doc,$reading('11','7',5)));
blockedPlan(fn()=>$project($approval,$doc,$reading('11','9',3)));
foreach([['status'=>'draft'],['company'=>8],['units'=>1],['cancelled'=>true],['returned'=>true],['order'=>'other'],['sku'=>'other']] as $invalid)
    blockedPlan(fn()=>$project($approval,$invalid+$doc,$after));
echo "Fiesta dry run passed. 5 main, 29 other, 2 invoiced, 3 absolute on 11 simulated listings. No writes.\n";

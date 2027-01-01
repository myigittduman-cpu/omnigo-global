<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AdminMonthClosing,Database,DirectMarketplaceReadClient,DirectMarketplaceServicePage,FiestaWebOrders,HepsiburadaClaims,HepsiburadaOrderMapper,
    HepsiburadaSalesOrders,HttpError,KoctasOrderMapper,RecentOrderSchema,Repository,WebsiteSchema,
    CancellationRequestEvents,DeliveryCipher,DeliveryMapper,DeliverySchema,OrderDetailMapper,PazaramaSalesMapper};

function verifyClosing(bool $value,string $case):void
{
    if(!$value)throw new RuntimeException($case);
}
function expectClosingError(callable $action,int $status):void
{
    try{$action();}catch(HttpError $error){
        verifyClosing($error->getCode()===$status,'Unexpected status');
        return;
    }
    throw new RuntimeException('Expected an HTTP error');
}

$source=['externalId'=>'e1','createdAt'=>'2026-11-10T12:00:00Z','cancelCents'=>2900,'grossCents'=>2900,'returnCents'=>0,
    'products'=>[['lineId'=>'a','quantity'=>1,'cancelledQuantity'=>1,'cancelCents'=>2900,'grossCents'=>2900,'returnCents'=>0,'shippingState'=>'cancelled']]];
$fingerprint=static fn(string $provider,string $line)=>hash('sha256',json_encode([1,$provider,'e1',strtotime($source['createdAt']),$line,1,2900],JSON_THROW_ON_ERROR));
$proof=[$fingerprint('trendyol','a')=>'CUSTOMER',$fingerprint('n11','')=>'CUSTOMER'];
$readBuyer=static function(string $channel,array $row,int $company=1)use($proof):int{
    $matcher=new \Omnigo\ClosingCancellationEvidence($company,$proof);
    $matcher->observe($channel,$row);
    return $matcher->buyer($row['cancelCents']);
};
verifyClosing($readBuyer('idefix',$source+['state'=>'CANCELED'])===2900,'Buyer shipment cancellation');
foreach(['REFUSED','MIXED','SPLIT'] as $s)verifyClosing($readBuyer('idefix',$source+['state'=>$s])===0,'No inferred buyer');
foreach(['trendyol','n11'] as $channel){
    verifyClosing($readBuyer($channel,$source)===2900,'Verified historical receipt');
    verifyClosing($readBuyer($channel,$source,2)===0,'Receipt bound to company');
    verifyClosing($readBuyer($channel,array_replace($source,['externalId'=>'e2']))===0,'Receipt bound to order');
    verifyClosing($readBuyer($channel,array_replace($source,['createdAt'=>'2026-11-11T12:00:00Z']))===0,'Receipt bound to date');
}
$current=$source;
$current['products'][0]['cancelledBy']='SELLER';
verifyClosing($readBuyer('trendyol',$current)===0,'New direct seller evidence overrides a historical receipt');
$current['products'][0]['cancelledBy']='CUSTOMER';
verifyClosing($readBuyer('trendyol',$current,2)===2900,'Live customer cancellation without a receipt');
$clock=new DateTimeImmutable('2026-12-10T21:03:00Z');
$admin=['role'=>'admin','id'=>1];
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
WebsiteSchema::install($db);
DeliverySchema::install($db);
$repository=new Repository($db);
$company=$repository->createCompany('Örnek',['Hepsiburada','Koçtaş','n11']);
$other=$repository->createCompany('Diğer',['Hepsiburada']);
$empty=$repository->createCompany('Bekliyor',['Koçtaş']);
$web=$repository->createCompany('Site',[]);
$automatic=$repository->createCompany('Otomatik',['Hepsiburada']);
$partial=$repository->createCompany('Kısmi',['Koçtaş']);
$requested=$repository->createCompany('Talep',['Pazarama']);
$unrelated=$repository->createCompany('Eşleşmeyen',['Pazarama']);
$mixed=$repository->createCompany('Karma',['Pazarama']);
$cipher=DeliveryCipher::withKey(random_bytes(32));
$service=new AdminMonthClosing($db,$cipher);
$save=static function(int $company,string $kind,array $value)use($db):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',
        [$company,$kind,json_encode($value,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$from='2026-10-31T21:00:00Z';
$through='2026-11-30T21:00:00Z';
$sync=['financial'=>['reportingReady'=>true,'from'=>$from,'through'=>$through]];
$save($company,'sync_hepsiburada',$sync);
$save($other,'sync_hepsiburada',$sync);
$save($automatic,'sync_hepsiburada',$sync);
$save($partial,'sync_koctas',['startDate'=>$from,'watermark'=>'2026-11-12T10:00:00Z']);
$save($company,'sync_koctas',['startDate'=>$from,'watermark'=>$through]);
$save($company,'channels',['name'=>'Trendyol','selected'=>false,'status'=>'inactive']);
$line=['order_line_state'=>'SHIPPED','price'=>300,'quantity'=>3,'offer_sku'=>'A','product_title'=>'Ürün',
    'cancelations'=>[['amount'=>100,'quantity'=>1]],'refunds'=>[['amount'=>50,'quantity'=>1,'refund_state'=>'REFUNDED'],
        ['amount'=>25,'quantity'=>1,'refund_state'=>'WAITING_REFUND']]];
$order=KoctasOrderMapper::map(['order_id'=>'private','currency_iso_code'=>'TRY','created_date'=>$from,
    'order_state'=>'SHIPPED','order_lines'=>[$line],'customer'=>['name'=>'Gizli kişi']]);
$save($company,'order_koctas',$order);
$save($other,'order_koctas',$order);
$save($partial,'order_koctas',$order);
$place=static function(int $id,string $number,string $date,array $states)use($db,$through):void{
    $items=[];
    foreach($states as $i=>$state){
        $items[]=['id'=>'line'.$i,'orderNumber'=>$number,'merchantId'=>'seller','quantity'=>1,'status'=>$state,
            'totalPrice'=>['currency'=>'TRY','amount'=>100],'merchantSKU'=>'sku','name'=>'Sample Product'];
    }
    $mapped=HepsiburadaOrderMapper::map(['orderNumber'=>$number,'orderDate'=>$date,'items'=>$items],'seller',$number)['order'];
    $claims=[];
    foreach(['line0','line1'] as $lineId){
        $claim=['id'=>'claim'.$lineId,'orderNumber'=>$number,'orderedAt'=>$date,'lineId'=>$lineId,
            'status'=>'Refunded','amountCents'=>500,'quantity'=>1];
        $claims[]=$claim;$claims[]=$claim;
    }
    $snapshot=HepsiburadaClaims::apply($mapped,$claims);
    $db->transaction(fn()=>(new HepsiburadaSalesOrders($db))->save($id,$snapshot,$through));
};
$place($company,'10001',$from,['CancelledByMerchant','Delivered','CancelledByCustomer','CancelledBySap']);
$place($company,'10002',$through,['CancelledByMerchant','Delivered']);
$place($other,'10001',$from,['CancelledByMerchant','Delivered']);
$place($automatic,'10001',$from,['CancelledByCustomer','Delivered','CancelledBySap']);
$raw=['orderId'=>'11111111-1111-1111-1111-111111111111','orderNumber'=>'123','orderDate'=>'2026-11-12 18:00',
    'currency'=>'TRY','orderAmount'=>455,'items'=>[]];
foreach([6,3] as $index=>$status){
    $raw['items'][]=['orderItemId'=>'22222222-2222-2222-2222-22222222222'.$index,'orderItemStatus'=>$status,
        'quantity'=>2,'product'=>['name'=>'Ürün','stockCode'=>'ABC'],'totalPrice'=>['currency'=>'TRY','value'=>$index?200:255]];
}
foreach([$requested,$unrelated,$mixed] as $index=>$owner){
    if($owner===$mixed)$raw['items'][1]['orderItemStatus']=13;
    $save($owner,'sync_pazarama',['startDate'=>$from,'watermark'=>$through]);
    $save($owner,'order_pazarama',PazaramaSalesMapper::order($raw));
    $source=$raw;$source['items'][$owner===$unrelated?1:0]['orderItemStatus']=18;
    if($owner===$mixed)$source['items'][1]['orderItemStatus']=18;
    $old=DeliveryMapper::pazarama($source);
    $old['details']=OrderDetailMapper::pazarama($source,$old);
    $delivery=DeliveryMapper::pazarama($raw);
    $delivery['details']=OrderDetailMapper::pazarama($raw,$delivery);
    $delivery['cancellationRequestHistory']=CancellationRequestEvents::advance($delivery,$old)['seen'];
    $sealed=$cipher->seal($owner,'order:Pazarama:'.$raw['orderId'],$delivery);
    $db->run('INSERT INTO delivery_orders (company_id,provider,external_id,city,active,payload,source_hash,updated) VALUES(?,?,?,?,?,?,?,?)',
        [$owner,'Pazarama',$raw['orderId'],'İstanbul',1,$sealed,'sample',$through]);
}
$db->run('INSERT INTO website_projects (project_key,company_id,payload,domain_token,created,updated) VALUES(?,?,?,?,?,?)',
    [FiestaWebOrders::PROJECT,$web,'{}','test',$from,$from]);
foreach([['paid',$from],['returned',$from],['cancelled',$from],['awaiting_transfer',$from],['due_on_delivery',$from],['paid',$through]] as $i=>[$state,$at]){
    $db->run('INSERT INTO website_orders (project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [FiestaWebOrders::PROJECT,(string)$i,(string)$i,'hash','eft',$state,5099,'{}',gmdate('c',strtotime($at)),$at]);
}
$db->pdo->exec('PRAGMA query_only=ON');
$report=$service->report($admin,$company,'2026-11',true,$clock);
$rows=array_column($report['rows'],null,'channel');
verifyClosing(array_keys($rows)===['Hepsiburada','n11','Koçtaş'],'Only active selected channels of the requested company');
verifyClosing($rows['Hepsiburada']===['channel'=>'Hepsiburada','orders'=>1,'gross'=>40000,'returned'=>500,
    'customer'=>10000,'panel'=>10000,'unclassified'=>0,'revenue'=>19500],'Source status, refund deduplication and historical boundaries');
verifyClosing($rows['Koçtaş']===['channel'=>'Koçtaş','orders'=>1,'gross'=>30000,'returned'=>5000,
    'customer'=>0,'panel'=>10000,'unclassified'=>0,'revenue'=>15000],'Allocate a partial cancellation once, only settled refunds');
verifyClosing($rows['n11']['orders']===null&&$report['issues']!==[],'Missing source cannot produce a zero sale');
verifyClosing($report['partial']&&$report['stats']['orders']===null&&$report['stats']['revenue']===null&&$report['stats']['panel']===null,
    'Incomplete coverage cannot yield a definitive total');
$store=$service->report($admin,$company,'2026-11',false,$clock);
verifyClosing($store['partial']&&!$store['admin']&&$store===AdminMonthClosing::forStore($report),'One snapshot produces both projections');
verifyClosing($store['issues']===['Bazı kayıtların doğrulanması bekleniyor.']
    &&AdminMonthClosing::forStore($store+['private'=>'hidden'])===$store,'No administrative notes in store projection');
verifyClosing($store['rows'][0]['revenue']===29500&&$store['stats']['revenue']===null,'Only verified customer deduction');
verifyClosing($store['rows'][2]['revenue']===25000&&$store['rows'][2]['customer']===0,'Do not deduct the residual in store reports');
verifyClosing(!str_contains(json_encode($store),'"panel"')&&!str_contains(json_encode($store),'"unclassified"')&&!str_contains(json_encode($store),'10001')
    &&!str_contains(json_encode($store),'private'),'No panel fields or private identifiers in store report');
$otherReport=$service->report($admin,$other,'2026-11',true,$clock);
verifyClosing(!$otherReport['partial']&&$otherReport['stats']['panel']===10000&&$otherReport['stats']['revenue']===9500,'Company isolation');
$known=$service->report($admin,$automatic,'2026-11',true,$clock);
verifyClosing(!$known['partial']&&$known['issues']!==[]&&$known['stats']['revenue']===19500&&$known['stats']['unclassified']===0
    &&!AdminMonthClosing::forStore($known)['partial']&&AdminMonthClosing::forStore($known)['issues']===[],
    'Platform cancellation is not deducted and informational notices permit a verified report');
$matched=$service->report($admin,$requested,'2026-11',true,$clock);
verifyClosing(!$matched['partial']&&$matched['stats']['orders']===1&&$matched['stats']['customer']===25500
    &&$matched['stats']['revenue']===20000,'Customer request and final cancellation on the exact Pazarama order line');
$different=$service->report($admin,$unrelated,'2026-11',true,$clock);
verifyClosing(!$different['partial']&&$different['stats']['customer']===0&&$different['stats']['revenue']===20000
    &&$different['stats']['panel']===25500&&$different['stats']['unclassified']===0&&$different['issues']===[],
    'Do not borrow another line or store request for the same order');
$split=$service->report($admin,$mixed,'2026-11',true,$clock);
verifyClosing(!$split['partial']&&$split['stats']['orders']===1&&$split['stats']['customer']===25500
    &&$split['stats']['panel']===20000&&$split['stats']['unclassified']===0&&$split['stats']['revenue']===0&&$split['issues']===[],
    'An unsupplied line after a request remains a panel deduction, separate from a confirmed buyer cancellation');
$splitStore=AdminMonthClosing::forStore($split);
verifyClosing(!$splitStore['partial']&&$splitStore['issues']===[]&&$splitStore['stats']['revenue']===20000
    &&!str_contains(json_encode($splitStore),'unclassified'),'Unclassified details stay internal');
$covered=$service->report($admin,$partial,'2026-11',true,$clock);
verifyClosing($covered['partial']&&$covered['stats']['orders']===null&&$covered['rows'][0]['orders']===1,
    'Partial periods expose only covered rows');
verifyClosing($service->report($admin,$empty,'2026-11',true,$clock)['stats']['gross']===null,'No coverage');
$webReport=$service->report($admin,$web,'2026-11',true,$clock);
verifyClosing($webReport['stats']['orders']===2&&$webReport['stats']['gross']===10198
    &&$webReport['stats']['returned']===5099&&$webReport['stats']['revenue']===5099,'Paid checkout only, no unpaid cancellations');
$current=$service->report($admin,$web,'2026-12',true,$clock);
verifyClosing($current['to']==='2026-12-11'&&$current['stats']['orders']===1,'Istanbul month to date');
$zero=$service->report($admin,$web,'2026-10',true,$clock);
verifyClosing($zero['stats']['orders']===0&&$zero['stats']['revenue']===0,'Connected checkout with no sales');
expectClosingError(fn()=>$service->report(['role'=>'client','id'=>3,'company_id'=>$company],$company,'2026-11',false,$clock),403);
expectClosingError(fn()=>$service->report($admin,999,'2026-11',true,$clock),404);
expectClosingError(fn()=>$service->report($admin,$company,'2027-01',true,$clock),400);

// Exercise the exact Orders API evidence contract and the current lossy local projection separately.
$event=['cancellationRequest'=>['requester'=>'BUYER'],'cancellationExecution'=>['cancelledBy'=>'MERCHANT']];
$snapshot=DirectMarketplaceServicePage::parse('amazontr','requests',['orders'=>[[
    'salesChannel'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY],'orderId'=>'example',
    'orderItems'=>[['orderItemId'=>'line1','cancellation'=>$event]],
]]],0)['items'];
$cancelled=[['payload'=>json_encode(['externalId'=>'example','createdAt'=>$from,'state'=>'CANCELED',
    'grossCents'=>1212,'cancelCents'=>1212,'products'=>[['lineId'=>'line1','quantity'=>2,'cancelledQuantity'=>2]]],JSON_THROW_ON_ERROR)]];
$method=new ReflectionMethod(AdminMonthClosing::class,'amazonRequested');
$approved=static fn(array $items):?int=>$method->invoke(null,$items,$cancelled,new DateTimeImmutable($from),new DateTimeImmutable($through),1212);
verifyClosing($approved($snapshot)===null,'Executed alone is not approval');
$full=$snapshot[0]+['cancellation'=>$event];
verifyClosing($approved([$full,$full])===1212,'Documented buyer request and merchant execution on the same line count once');
verifyClosing($approved([$full,$snapshot[0]])===null,'Conflicting cancellation evidence');
$full['cancellation']['cancellationExecution']['cancelledBy']='BUYER';
verifyClosing($approved([$full])===1212,'A confirmed self-cancellation counts');
$full['cancellation']['cancellationExecution']['cancelledBy']='AMAZON';
verifyClosing($approved([$full])===null,'Do not ascribe a platform execution to a merchant');
echo "Yönetici ay kapanışı, kanıt, tutar, tarih, erişim ve mağaza ayrımı kontrolleri geçti.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{AmazonOrderDelivery,Database,DeliveryCipher,DeliveryFilters,DeliveryRepository,DeliverySchema,DeliverySelection,DirectMarketplacePages,ShipmentOrderIngestor,ShipmentSchema};

function verify(bool $condition,string $message):void
{
    if(!$condition)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
ShipmentSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Other store')");
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[1,json_encode(['deliveryCities'=>['Sivas'],'activeDeliveryCities'=>['Sivas']])]);
ShipmentOrderIngestor::activate($db,1,time()-86400);
$cipher=DeliveryCipher::withKey(str_repeat('b',32));
$source=new AmazonOrderDelivery($db,$cipher);
$ref='403-1111111-2222222';
$raw=['orderId'=>$ref,'createdTime'=>gmdate('c',time()-120),'lastUpdatedTime'=>gmdate('c',time()-90),
    'salesChannel'=>['marketplaceId'=>'A33AVAJ2PDY3EV'],'fulfillment'=>['fulfilledBy'=>'MERCHANT','fulfillmentStatus'=>'UNSHIPPED'],
    'orderItems'=>[['orderItemId'=>'line-1','product'=>['sellerSku'=>'FIX-11','title'=>'Örnek ürün'],'quantityOrdered'=>1]],
    'recipient'=>['deliveryAddress'=>['countryCode'=>'TR','city'=>'Sivas','districtOrCounty'=>'Merkez']],
    'proceeds'=>['grandTotal'=>['amount'=>'1200','currencyCode'=>'TRY']]];
$batch=DirectMarketplacePages::orders('amazontr',['orders'=>[$raw]],0,true);
$order=$batch['items'][0];$delivery=$batch['deliveries'][$ref];
$cancelled=$raw;
unset($cancelled['proceeds']);
$cancelled['fulfillment']['fulfillmentStatus']='CANCELLED';
$cancelled['orderItems'][0]['quantityOrdered']=0;
$cancelled['orderItems'][0]['fulfillment']=['quantityFulfilled'=>0,'quantityUnfulfilled'=>0];
$cancelled['orderItems'][0]['product']['price']=['unitPrice'=>['currencyCode'=>'TRY','amount'=>'37.24']];
$parse=static fn(array $row):array=>DirectMarketplacePages::orders('amazontr',['orders'=>[$row]],0)['items'][0];
$parsed=$parse($cancelled);
verify($parsed['state']==='CANCELED'&&$parsed['amazonRemainingCents']===0&&!isset($parsed['grossCents'])
    &&$parsed['products'][0]['unitPriceCents']===3724,'Preserve the unit price separately from the unreported checkout total.');
$cancelled['orderItems'][0]['fulfillment']['quantityFulfilled']=1;
verify(!isset($parse($cancelled)['amazonRemainingCents']),'A fulfilled item must not imply a zero sale.');
unset($cancelled['orderItems'][0]['fulfillment']);
verify(!isset($parse($cancelled)['amazonRemainingCents']),'Missing quantities are not zero.');
$cancelled['orderItems']=[];
verify(!isset($parse($cancelled)['amazonRemainingCents']),'An empty item list is not evidence of zero sales.');
verify(!isset($order['recipient'],$order['address'])&&$delivery['city']==='Sivas','Kişisel alanlar mali sipariş özetine yazılmamalı.');
$save=fn(int $company,array $contact,array $changes=[])=>$db->transaction(fn()=>$source->store($company,$order,$contact,$changes));
$save(2,$delivery);$save(1,$delivery);
$repo=new DeliveryRepository($db,$cipher);
$bad=$repo->listing(1,'all',AmazonOrderDelivery::PROVIDER,'all',0,50,true)['items'];
verify(count($bad)===1&&$bad[0]['issues']===['Teslimat adresi eksik','Alıcı adı eksik'],'Adres gizliyken Amazon siparişi eksik bilgilerle listede görünmeli.');
verify(!$db->one('SELECT id FROM shipment_entries')&&!$db->one('SELECT id FROM delivery_orders WHERE company_id=2'),'Eksik teslimata kargo kaydı oluşturulmamalı ve firma sınırı korunmalı.');
$correction=['buyerName'=>'Örnek alıcı','recipientName'=>'Örnek kişi','address'=>'Örnek Cd. 1','city'=>'Sivas','district'=>'Merkez','postalCode'=>'58000'];
$save(1,$delivery,$correction);$save(1,$delivery);
$matched=$repo->listing(1,'Sivas',AmazonOrderDelivery::PROVIDER,'all',0,50,true,['query'=>$ref])['items'];
verify(count($matched)===1&&!$matched[0]['issues']&&$matched[0]['recipientName']===$correction['recipientName'],'Doğrulanmış alıcı ve adres teslimatta tam sipariş numarasıyla bulunmalı.');
verify((int)$db->one('SELECT COUNT(*) AS n FROM shipment_entries')['n']===1,'Aynı Amazon siparişi tekrar gelince Kargo Fişi satırı çoğalmamalı.');
$orderRows=$db->all('SELECT company_id,id,provider,external_id,document_id,version,payload,updated FROM delivery_orders');
verify(!str_contains($orderRows[0]['payload'],$correction['recipientName']),'Teslimat bilgileri şifreli saklanmalı.');
$fromAmazon=$raw;$fromAmazon['fulfillment']['fulfilledBy']='AMAZON';
verify(AmazonOrderDelivery::evidence($fromAmazon)===null,'Amazon tarafından gönderilen ürünler satıcı sevkiyatına girmemeli.');
$save(1,[...$delivery,'state'=>'cancelled','updatedAt'=>gmdate('c')]);
verify($repo->listing(1,'all',AmazonOrderDelivery::PROVIDER,'all',0,50,true)['total']===0
    &&$db->one('SELECT row_status FROM shipment_entries')['row_status']==='cancelled','İptal kaydı sevk listesinden çıkmalı ve mevcut kargo kaydına yansımalı.');
$shipped=$raw;
$shipped['fulfillment']['fulfillmentStatus']='SHIPPED';
$shipped['orderId']=$second='403-2222222-3333333';
$shipped['packages']=[['packageReferenceId'=>'box','trackingNumber'=>'00123456','carrier'=>'Yurtici Kargo',
    'packageStatus'=>['status'=>'SHIPPED'],'packageItems'=>[['orderItemId'=>'line-1','quantity'=>1]]]];
$masked=AmazonOrderDelivery::evidence($shipped);
verify(AmazonOrderDelivery::evidence(['packages'=>[]]+$shipped)['amazonLabels']===[],'Explicitly empty packages clear stale labels.');
$detail=$shipped;
$detail['recipient']['deliveryAddress']+=['addressLine1'=>'Örnek Cd. 1','name'=>'Örnek kişi','postalCode'=>'58000'];
$duplicate=$shipped;$duplicate['packages'][]=$shipped['packages'][0];
verify(!AmazonOrderDelivery::evidence($duplicate)['amazonLabels'],'Ambiguous packages must not share a label.');
$duplicate['packages'][0]['packageStatus']['status']='CANCELLED';
verify(AmazonOrderDelivery::evidence($duplicate)['amazonLabels']===$masked['amazonLabels'],'A void label must not hide the replacement.');
$config=['clientId'=>'fixture','clientSecret'=>'fixture','refreshToken'=>'fixture'];
$read=new Omnigo\DirectMarketplaceReadClient(static function(string $url)use($detail):array{
    if(str_contains($url,'auth/o2/token'))return ['access_token'=>'fixture'];
    parse_str(parse_url($url,PHP_URL_QUERY),$query);
    verify($query['includedData']==='FULFILLMENT,PROCEEDS,RECIPIENT,PACKAGES','Do not request the separate purchaser data set.');
    return ['orders'=>[$detail+['buyer'=>['buyerName'=>'UnneededBuyer','buyerEmail'=>'unused@example.invalid']]]];
});
$shippingBatch=DirectMarketplacePages::orders('amazontr',$read->orders('amazontr',$config,time()-3600,time()-120,0,null,time()+15,false,true),0,true);
$shippingContact=$shippingBatch['deliveries'][$second];
verify(!str_contains(json_encode($shippingBatch,JSON_THROW_ON_ERROR),'UnneededBuyer')
    &&!str_contains(json_encode($shippingBatch,JSON_THROW_ON_ERROR),'unused@example.invalid')
    &&$shippingContact['recipientName']===$detail['recipient']['deliveryAddress']['name']
    &&$shippingContact['address']===$detail['recipient']['deliveryAddress']['addressLine1']
    &&$shippingContact['amazonLabels']===$masked['amazonLabels'],'Preserve shipping fields only, even if the service returns buyer details.');
$expectedRef=$second;
$client=new Omnigo\DirectMarketplaceReadClient(static function($url)use(&$detail,&$expectedRef){
    if(str_contains($url,'auth/o2/token'))return ['access_token'=>'fixture'];
    verify(str_contains($url,'/orders/'.$expectedRef.'?')&&str_contains($url,'PACKAGES'),'Wrong detail request.');
    return ['order'=>$detail];
});
$complete=static fn($entries)=>AmazonOrderDelivery::completePage($entries,$client,$config,time()+15);
$contacts=$complete([$second=>$masked]);
verify($contacts[$second]['address']==='Örnek Cd. 1','Detail must fill an empty street.');
verify($complete([$second=>['postalCode'=>'01000']+$masked])[$second]['address']==='','Postal conflict must not merge.');
$detail['orderId']=$ref;
verify($complete([$second=>$masked])[$second]['address']==='','Mismatched orders must not merge.');
$detail['orderId']=$second;
$secondOrder=$parse($shipped);
$db->transaction(fn()=>$source->store(1,$secondOrder,['address'=>'Örnek Cd. 1']+$masked));
$checkCursor=0;
verify(isset(AmazonOrderDelivery::retryCandidates($db,1,[],$checkCursor)[$second]),'A missing recipient alone requires retry.');
$db->transaction(fn()=>$source->store(1,$secondOrder,$masked));
$cursor=0;
$retry=AmazonOrderDelivery::retryCandidates($db,1,[],$cursor);
verify(isset($retry[$second]),'An incomplete order must be retried even on an empty page.');
unset($detail['recipient']['deliveryAddress']['addressLine1']);
$retry=$complete($retry);
verify(!empty($retry[$second]['recipientName'])&&$retry[$second]['address']==='','Accept a recipient-only retry.');
$db->transaction(fn()=>$source->recover(1,['address'=>'Other street']+$retry[$second]));
verify(!$db->one("SELECT id FROM shipment_entries WHERE row_status='shipped'"),'Reject conflicting streets.');
$db->transaction(fn()=>$source->recover(1,['retryVersion'=>0]+$retry[$second]));
verify(!$db->one("SELECT id FROM shipment_entries WHERE row_status='shipped'"),'Ignore stale snapshots.');
$db->transaction(fn()=>$source->recover(1,$retry[$second]));
$db->transaction(fn()=>$source->recover(1,$retry[$second]));
$db->transaction(fn()=>$source->store(1,$secondOrder,['amazonLabels'=>null]+$masked));
$row=$db->one('SELECT * FROM delivery_orders WHERE external_id=?',[$second]);
$view=$repo->operational($row,true);
verify(!$view['issues']&&$view['address']==='Örnek Cd. 1'&&$view['recipientName']==='Örnek kişi','A masked replay lost the verified delivery.');
verify(($view['shippingLabels'][0]['value']??null)==='00123456'&&$view['shippingLabels'][0]['carrier']==='Yurtici Kargo','Missing tracking or carrier.');
$shipment=$db->all("SELECT * FROM shipment_entries WHERE row_status='shipped'");
verify(count($shipment)===1,'A retry must create one shipped receipt.');
$receipt=(new Omnigo\ShipmentRepository($db,$cipher))->export(1,['Sivas',AmazonOrderDelivery::PROVIDER,$shipment[0]['month']],ids:[(int)$shipment[0]['id']]);
verify($receipt['items'][0]['shippingLabels']===$view['shippingLabels'],'Receipt and delivery labels must agree.');
verify(!AmazonOrderDelivery::retryCandidates($db,1,[],$cursor),'Stop retrying completed receipts.');
// A fully addressed shipment can be missing its tracking label after the order watermark advances.
$db->transaction(fn()=>$source->store(1,$secondOrder,['amazonLabels'=>[]]+$masked));
$cursor=0;
$labelRetry=$source->labelCandidate(1,[],$cursor);
verify(isset($labelRetry[$second]['labelOnly']),'Missing label must be retried independently.');
$detail=$shipped;
$labelData=$complete($labelRetry)[$second];
$readLabel=fn()=>$repo->decode($db->one('SELECT * FROM delivery_orders WHERE external_id=?',[$second]));
$prior=$readLabel();
$db->transaction(fn()=>$source->recover(1,['reportLines'=>[['line-1','other',1]]]+$labelData));
verify($prior===$readLabel(),'Ignore mismatched shipment lines.');
$db->transaction(fn()=>$source->recover(1,$labelData));
$db->transaction(fn()=>$source->recover(1,$labelData));
$after=$readLabel();
verify(($after['details']['amazonLabels']['line-1']['value']??'')==='00123456'&&$after['version']===$prior['version']+1,'Attach verified tracking once.');
verify($prior['address']===$after['address']&&$prior['details']['recipientName']===$after['details']['recipientName'],'Label lookup must not replace contacts.');
$cursor=0;
verify(!$source->labelCandidate(1,[],$cursor),'Do not request a verified label again.');
$third=$shipped;$third['orderId']=$thirdRef='403-3333333-4444444';
$thirdOrder=$parse($third);
$maskedThird=AmazonOrderDelivery::evidence($third);
$saveThird=fn(array $changes=[])=>$db->transaction(fn()=>$source->store(1,$thirdOrder,$maskedThird,$changes));
$saveThird();
$readThird=fn()=>$repo->operational($db->one('SELECT * FROM delivery_orders WHERE external_id=?',[$thirdRef]),true);
$fields=array_column(Omnigo\DeliveryCorrectionFields::describe($readThird()),null,'key');
verify(str_contains($fields['address']['message'],'Satıcı Merkezi'),'Show the seller panel fallback when Amazon masks the address.');
verify(str_contains($fields['recipientName']['message'],'Satıcı Merkezi'),'Show the recipient fallback.');
$saveThird(array_diff_key($correction,['buyerName'=>true]));
$saveThird();
$corrected=$readThird();
verify(!$corrected['issues']&&$corrected['buyerName']===''&&$corrected['recipientName']===$correction['recipientName']&&$corrected['address']===$correction['address'],'Keep verified shipping details separate from the buyer.');
verify((int)$db->one("SELECT COUNT(*) AS n FROM shipment_entries WHERE row_status='shipped'")['n']===2,'Only one additional receipt is allowed.');
$fourth=$shipped;$fourth['orderId']=$fourthRef='403-4444444-5555555';
$expectedRef=$fourthRef;
$fourthOrder=$parse($fourth);
$db->transaction(fn()=>$source->store(1,$fourthOrder,AmazonOrderDelivery::evidence($fourth)));
foreach(['name'=>'Test Recipient','addressLine1'=>'Test Street 1'] as $key=>$field){
    $detail=$fourth;
    $detail['recipient']['deliveryAddress'][$key]=$field;
    $cursor=0;
    $batch=$complete(AmazonOrderDelivery::retryCandidates($db,1,[],$cursor));
    $db->transaction(fn()=>$source->recover(1,$batch[$fourthRef]));
}
$filled=$repo->operational($db->one('SELECT * FROM delivery_orders WHERE external_id=?',[$fourthRef]),true);
verify(!$filled['issues']&&$filled['recipientName']==='Test Recipient'&&$filled['address']==='Test Street 1','Merge a street-only retry into the unchanged recipient.');
$terminal=$fourth;
$terminal['recipient']['deliveryAddress']=['name'=>'Discard','addressLine1'=>'Discard','city'=>'Ankara','postalCode'=>'06000'];
$terminal['lastUpdatedTime']=gmdate('c');
foreach (['CANCELLED','DELIVERED'] as $status) {
    $terminal['fulfillment']['fulfillmentStatus']=$status;
    $event=AmazonOrderDelivery::evidence($terminal);
    verify($event['recipientName']===''&&$event['address']===''&&$event['postalCode']===''&&$event['amazonLabels']===null,'No contact refresh on terminal states.');
}
$db->transaction(fn()=>$source->store(1,$fourthOrder,$event));
$stored=$repo->decode($db->one('SELECT * FROM delivery_orders WHERE external_id=?',[$fourthRef]));
verify($stored['shippingState']==='delivered'&&$stored['address']==='Test Street 1'&&$stored['details']['recipientName']==='Test Recipient','Keep the original shipping snapshot.');
$report=fn()=>Omnigo\AmazonDeliveryRetention::summarize($db,$cipher,1);
verify($report()['ageUnconfirmed']===1,'A recent observation is not a delivery timestamp.');
$db->run('UPDATE delivery_orders SET updated=? WHERE external_id=?',[gmdate('c',time()-31*86400),$fourthRef]);
$history=fn()=>$db->all('SELECT * FROM delivery_orders ORDER BY id');
$before=$history();
verify($report()===['delivered'=>1,'observedAtLeast30Days'=>1,'ageUnconfirmed'=>0,'contactStillPresentAfter30Days'=>1],'Count aged snapshots only.');
verify($history()===$before,'Retention reporting must be read-only.');
echo "Amazon scope, withheld address, verified correction, encrypted records, order search, deduplication and cancellation passed.\n";

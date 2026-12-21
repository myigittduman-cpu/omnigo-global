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
echo "Amazon scope, withheld address, verified correction, encrypted records, order search, deduplication and cancellation passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,Repository,DeliverySchema,ShipmentSchema,SupportSchema,NotificationSchema,DeliveryCipher,DeliveryMapper,DeliveryRepository,DeliverySelection,DeliveryPlan,DeliveryDispatchScope,DeliveryTrackingCodes,DeliveryTracking,DeliveryTrackingStatus,DeliveryDocuments,BackupArchive,HttpError};
function check(bool $value,string $message):void{if(!$value)throw new RuntimeException($message);}
function rejects(callable $action,int $status):void{try{$action();}catch(HttpError $error){check($error->getCode()===$status,'HTTP '.$status);return;}throw new RuntimeException('İstek reddedilmeli.');}
function database():Database{
    $db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
    SupportSchema::migrate($db);NotificationSchema::migrate($db);DeliverySchema::install($db);ShipmentSchema::install($db);
    return $db;
}
$db=database();$repository=new Repository($db);
$first=$repository->createCompany('Vizyona');$second=$repository->createCompany('Fiesta Ankastre');
$db->run("INSERT INTO users(email,name,password,role) VALUES('admin@example.invalid','Yönetici','unused','admin')");$user=$db->insertId();
$key=str_repeat('t',32);$cipher=DeliveryCipher::withKey($key);$orders=new DeliveryRepository($db,$cipher);
$raw=['orderNumber'=>'ORDER-1','id'=>101,'customerfullName'=>'Sipariş Sahibi','shipmentPackageStatus'=>'Picking',
    'shippingAddress'=>['fullName'=>'Teslim Alacak Kişi','gsm'=>'05000000000','city'=>'Ankara','district'=>'Çankaya','address'=>'Gizli teslimat adresi'],
    'lines'=>[['orderLineId'=>501,'productName'=>'Test ürünü','stockCode'=>'SKU-1','quantity'=>1,'orderItemLineItemStatusName'=>'Picking']]];
$source=DeliveryMapper::n11($raw);$source['details']=Omnigo\OrderDetailMapper::n11($raw,$source);
foreach([$first,$second] as $company)$orders->ingest($company,$source,false);
foreach([$first,$second] as $company)$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,'sync_n11',json_encode(['returnRequests'=>['items'=>[],'checkedAt'=>gmdate('c')]]),gmdate('c')]);
$firstRow=$db->one('SELECT * FROM delivery_orders WHERE company_id=?',[$first]);
$secondRow=$db->one('SELECT * FROM delivery_orders WHERE company_id=?',[$second]);
$document=DeliveryPlan::documentOrder($orders->operational($firstRow,true));
$otherDocument=DeliveryPlan::documentOrder($orders->operational($secondRow,true));
$labelCode=static function()use($first,$source,$db,$cipher){
    $key=Omnigo\DeliveryFulfillment::key($source,$source['details']['products'][0]);
    $items=(new Omnigo\ShipmentDataQuality($db,$cipher))->enrich($first,
        [['id'=>1,'provider'=>$source['provider'],'quantity'=>1]],
        [[['id'=>1,'provider'=>$source['provider'],'source_key'=>$key],['sourceDeliveryId'=>$source['externalId']]]],
        forExport:true,includeShippingLabels:true);
    return $items[0]['deliveryCode']??null;
};
check($labelCode()===null&&!(int)$db->one('SELECT COUNT(*) n FROM delivery_tracking_codes')['n'],'Preview cannot allocate a tracking number');
$candidates=['00123456','00123456','98123456'];
$codes=new DeliveryTrackingCodes($db,function()use(&$candidates){return array_shift($candidates);});
$firstCode=$codes->attach($first,[$document])[0]['deliveryCode'];
$secondCode=$codes->attach($second,[$otherDocument])[0]['deliveryCode'];
check($labelCode()===$firstCode,'Only the matching store and source document can supply the tracking number');
check($firstCode==='00123456'&&$secondCode==='98123456','Baştaki sıfır korunur; başka mağazadaki kod çakışması yeniden üretilir.');
check($codes->attach($first,[$document])[0]['deliveryCode']===$firstCode,'Yeniden baskı aynı kodu kullanır.');
rejects(fn()=>(new DeliveryTrackingCodes($db,fn()=>$firstCode))->attach($first,[[...$document,'orderNumber'=>'ANOTHER-ORDER']]),503);
rejects(fn()=>$codes->attach($second,[$document]),404);
check($db->one('SELECT * FROM delivery_orders WHERE id=?',[$firstRow['id']])===$firstRow,'Kod ayırma sipariş, sürüm ve kaynak bağlantısını değiştirmez.');
try{$db->run("INSERT INTO delivery_tracking_codes VALUES(?,?,?,?,?)",[$firstCode,$second,str_repeat('f',64),'[]',gmdate('c')]);throw new LogicException('Tekrarlanan kod kabul edildi.');}catch(PDOException){}

$selection=new DeliverySelection($db,$orders);
$input=['city'=>'Ankara','deliveryDate'=>'2026-12-02','orders'=>[['id'=>(int)$firstRow['id'],'version'=>1]]];
$snapshot=$selection->snapshot($first,$input);
check($snapshot['orders'][0]['deliveryCode']===$firstCode,'PDF ve Excel seçim kaynağı aynı kodu alır.');
check($selection->snapshot($first,[...$input,'deliveryDate'=>'2026-12-03'])['orders'][0]['deliveryCode']===$firstCode,'İndirme tarihi kodu değiştirmez.');
check(!isset($snapshot['orders'][0]['sourceOrderIds']),'İç kaynak üyeliği evrak API çıktısına taşınmaz.');
$before=(int)$db->one('SELECT COUNT(*) AS n FROM delivery_tracking_codes')['n'];
rejects(fn()=>$selection->snapshot($first,[...$input,'orders'=>[['id'=>(int)$firstRow['id'],'version'=>99]]]),409);
check((int)$db->one('SELECT COUNT(*) AS n FROM delivery_tracking_codes')['n']===$before,'Geçersiz seçim kod ayırmaz.');
$archives=new DeliveryDocuments($db,$cipher,$orders);
$archived=$archives->create($first,$user,[...$input,'requestId'=>str_repeat('a',32)]);
check($archives->get($first,$archived['id'])['orders'][0]['deliveryCode']===$firstCode,'Arşiv ve doğrudan çıktı aynı kodu kullanır.');

$lookup=new DeliveryTracking($db,$cipher);
check($lookup->lookup($firstCode,$first)['code']===$firstCode,'Store code mismatch');
rejects(fn()=>$lookup->lookup($firstCode,$second),404);
rejects(fn()=>$lookup->lookup($secondCode,$first),404);
$result=$lookup->lookup($firstCode);
check($result['status']==='pending','Gerçek sevkiyat durumu okunur.');
check(array_keys($result)===['code','status','statusLabel','checkedAt'],'Genel yanıt yalnız izinli alanları içerir.');
foreach(['05000000000','Gizli','Sipariş Sahibi','Teslim Alacak','ORDER-1','SKU-1'] as $secret)check(!str_contains(json_encode($result),$secret),'Kişisel ve sipariş bilgisi genel yanıta çıkmaz.');
foreach([12345678,'0012345','001234567','00123456\n','<script>','AAAAAAAA','99999999',null] as $invalid)rejects(fn()=>$lookup->lookup($invalid),404);

$deliveredRaw=[...$raw,'shipmentPackageStatus'=>'Delivered','lines'=>[[...$raw['lines'][0],'orderItemLineItemStatusName'=>'Delivered']]];
$delivered=DeliveryMapper::n11($deliveredRaw);$delivered['details']=Omnigo\OrderDetailMapper::n11($deliveredRaw,$delivered);
$orders->ingest($first,$delivered,false);
check($lookup->lookup($firstCode)['status']==='delivered','Aktarım sonrası teslim edildi durumu aynı kodda güncellenir.');
check(DeliveryTrackingStatus::describe([['fulfillmentStatus'=>'shipped'],['fulfillmentStatus'=>'delivered']])['status']==='mixed','Kısmi teslimat tamamlandı diye gösterilmez.');
check(DeliveryTrackingStatus::describe([['fulfillmentStatus'=>'delivered','fulfillmentNeedsReview'=>true]])['status']==='review','Doğrulanmamış durum teslim edildi sayılmaz.');
check(DeliveryTrackingStatus::describe([['fulfillmentStatus'=>'cancelled','approvedReturnLines'=>['line1'=>1]]])['status']==='returned','İade iptal olarak gösterilmez.');
check(DeliveryTrackingStatus::describe([['fulfillmentStatus'=>'cancelled','shippingState'=>'undelivered']])['status']==='undelivered','Teslim edilemeyen kayıt iptal olarak gösterilmez.');
check(DeliveryTrackingStatus::describe([['fulfillmentStatus'=>'cancelled']])['status']==='review','Boş ürün grubu tek başına iptal kanıtı sayılmaz.');

$grouped=DeliveryDispatchScope::exportOrders([$document,[...$document,'id'=>999,'externalId'=>'package-2']]);
check(count($grouped)===1&&$grouped[0]['sourceOrderIds']===[(int)$firstRow['id'],999],'Aynı evraktaki paketler tek takip kimliğinde toplanır.');
check(count(DeliveryDispatchScope::exportOrders([$document,[...$document,'id'=>999,'details'=>[...$document['details'],'deliveryAddress'=>'Başka adres']]]))===2,'Farklı teslimat adreslerinin kod kimliği ayrıdır.');

$archive=BackupArchive::create($db,$key);$restored=database();BackupArchive::restore($restored,$archive,$key);
check($restored->all('SELECT * FROM delivery_tracking_codes ORDER BY code')===$db->all('SELECT * FROM delivery_tracking_codes ORDER BY code'),'Yedek geri yüklemede kodlar ve teslimat bağlantıları korunur.');
check((new DeliveryTracking($restored,$cipher))->lookup($firstCode)['status']==='delivered','Geri yükleme sonrası kod çalışır.');

$changed=[...$delivered,'address'=>'Yeni adres','details'=>[...$delivered['details'],'deliveryAddress'=>'Yeni adres']];
$orders->ingest($first,$changed,false);
rejects(fn()=>$lookup->lookup($firstCode),404);
check((bool)$db->one('SELECT code FROM delivery_tracking_codes WHERE code=?',[$firstCode]),'Eski kod başka kişiye verilmek için serbest bırakılmaz.');
echo "Teslimat kodu: benzersizlik, çakışma, tekrar baskı, mağaza ayrımı, kişisel veri sınırı, canlı durum ve yedek testleri geçti.\n";

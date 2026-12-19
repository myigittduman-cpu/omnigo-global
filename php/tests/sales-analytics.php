<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,Repository,SalesAnalytics,SalesCalendar,KoctasOrderMapper,KoctasProductMapper,HttpError};
function check(bool $ok,string $name): void { if (!$ok) throw new RuntimeException($name); }
function rejects(callable $fn,int $code): void { try{$fn();}catch(HttpError $e){check($e->getCode()===$code,'Hata kodu');return;}throw new RuntimeException('Hata bekleniyordu'); }
check(SalesCalendar::day('2026-09-30T21:00:00Z')==='2026-10-01','Türkiye ay sınırı');
$clock=new DateTimeImmutable('2026-10-09T00:01:00+03:00');
$snapshot=['channel'=>'Koçtaş','month'=>'2026-10','dailySales'=>['from'=>'2026-09-30T21:00:00Z','through'=>'2026-10-08T20:59:59Z','days'=>[]]];
check(!SalesCalendar::today([$snapshot],$clock)['channels'][0]['available'],'Düne kadar olan aktarım bugün sıfır değildir');
$snapshot['dailySales']['through']='2026-10-08T21:00:30Z';
$today=SalesCalendar::today([$snapshot],$clock)['channels'][0];check($today['available']&&$today['orders']===0&&$today['netCents']===0,'Doğrulanmış sıfır');
$snapshot['dailySales']['from']='2026-10-08T21:00:10Z';check(!SalesCalendar::today([$snapshot],$clock)['channels'][0]['available'],'Eksik gün sıfır değildir');
$line=['order_line_state'=>'SHIPPED','price'=>300,'quantity'=>3,'offer_sku'=>'A','product_title'=>'Örnek A','cancelations'=>[['amount'=>100,'quantity'=>1]],'refunds'=>[['amount'=>100,'quantity'=>1,'refund_state'=>'REFUNDED'],['amount'=>100,'quantity'=>1,'refund_state'=>'WAITING_REFUND']],'product_medias'=>[['mime_type'=>'image/jpeg','media_url'=>'https://images.example.test/product.jpg']]];
$product=KoctasProductMapper::map($line,30000,10000,10000);
check($product['netQuantity']===1&&$product['netCents']===10000,'İptal ve tamamlanmış iade adedi');
$missing=$line;unset($missing['cancelations'][0]['quantity']);check(KoctasProductMapper::map($missing,30000,10000,10000)['netQuantity']===null,'İade adedi tahmin edilmez');
foreach(['javascript:alert(1)','http://images.example.test/a.jpg','https://user:pass@images.example.test/a.jpg','https://127.0.0.1/a','https://printer.local/a','https://images.example.test:8443/a'] as $url)check(KoctasProductMapper::imageUrl($url)===null,'Geçersiz görsel');
$mediaPath='/media/product/image/1850c14a-43bd-4c35-9abf-de894575c6e0';
check(KoctasProductMapper::imageUrl($mediaPath)==='https://koctas.mirakl.net'.$mediaPath,'Koçtaş göreli görsel yolu');
check(KoctasProductMapper::imageUrl('//evil.example/image')===null&&KoctasProductMapper::imageUrl('/media/product/image/../../etc/passwd')===null,'Göreli yol sınırı');
check(KoctasProductMapper::mediaUrl([['type'=>'SMALL','mime_type'=>'JPG','media_url'=>'https://images.example.test/small.jpg'],['type'=>'LARGE','mime_type'=>'JPG','media_url'=>$mediaPath]])==='https://koctas.mirakl.net'.$mediaPath,'Büyük görsel seçilir');
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$repo=new Repository($db);$company=$repo->createCompany('Birinci');$other=$repo->createCompany('İkinci');$client=['role'=>'client'];$admin=['role'=>'admin'];
$save=function(int $company,string $kind,array $value)use($db):void{$db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,json_encode($value),gmdate('c')]);};
$state=['startDate'=>'2026-09-30T21:00:00Z','watermark'=>'2026-10-08T22:00:00Z','detailsVersion'=>1];$save($company,'sync_koctas',$state);
$make=function(string $id,string $at,array $line):array{return KoctasOrderMapper::map(['order_id'=>$id,'currency_iso_code'=>'TRY','created_date'=>$at,'order_state'=>'SHIPPED','order_lines'=>[$line],'customer'=>['name'=>'Gizli alıcı']]);};
$first=$make('one','2026-09-30T21:00:00Z',$line);$save($company,'order_koctas',$first);
$second=$line;$second['quantity']=5;$second['offer_sku']='B';$second['product_title']='Örnek B';$second['cancelations']=[];$second['refunds']=[];$second['price']=250;
$save($company,'order_koctas',$make('two','2026-10-01T20:59:59Z',$second));
$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='order_koctas' AND json_extract(payload,'$.externalId')='two'",
    [json_encode([...$make('two','2026-10-01T20:59:59Z',$second),'province'=>'Bursa','city'=>'Bursa','invoiceAddress'=>['city'=>'Bursa']]),$company]);
$save($company,'order_koctas',$make('next','2026-10-01T21:00:00Z',$second));
$save($other,'order_koctas',$make('foreign','2026-10-01T10:00:00Z',$second));
$service=new SalesAnalytics($db);$result=$service->report($client,$company,'Koçtaş','2026-10-01','2026-10-01');
check($result['totals']['orders']===2&&$result['totals']['grossCents']===55000&&$result['totals']['netCents']===35000,'Dahil tarih sınırları, satır tutarı adede çarpılmaz, firma yalıtımı');
check(array_column($result['topProducts'],'netQuantity')===[5,2]&&$result['topProducts'][0]['sku']==='B','Müşteri TOP 10 iptal sonrası adedi, iadeyi ikinci kez düşmez.');
$adminResult=$service->report($admin,$company,'Koçtaş','2026-10-01','2026-10-01');
check(array_column($adminResult['topProducts'],'netQuantity')===[5,1],'Yönetici TOP 10 net adet sıralaması');
$customerReport=\Omnigo\CustomerTurnoverDisplay::project($result);
check($customerReport['totals']['turnoverCents']===45000&&$customerReport['totals']['soldUnits']===7,'Müşteri toplam cirosu ve adedi satış eksi iptal olmalı.');
check(!str_contains(json_encode($result),'Gizli alıcı'),'Kişisel veri yayılmaz');
$result=$service->report($client,$company,'Koçtaş','2026-10-01','2026-10-02');check($result['topProducts'][0]['netQuantity']===10&&$result['productCount']===2,'Ürünler birleştirilir');
check(!$service->report($client,$company,'n11','2026-10-01','2026-10-01')['available'],'Bağlantısız panel sıfır değildir');
check(!$service->report($client,$other,'Koçtaş','2026-10-01','2026-10-01')['available'],'Başka firmanın aktarımı kullanılmaz');
rejects(fn()=>$service->report($client,$company,'Koçtaş','2026-10-02','2026-10-01'),400);
rejects(fn()=>$service->report($client,$company,'Koçtaş','2024-01-01','2026-10-01'),400);
rejects(fn()=>$service->report($client,$company,'Yok','2026-10-01','2026-10-01'),404);
$channel=array_values(array_filter($repo->records($company,'channels',$admin),fn($r)=>$r['name']==='Koçtaş'))[0];
$inactive=['name'=>'Koçtaş','status'=>'inactive','storeName'=>'','connection'=>'not_connected'];$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($inactive),$channel['id']]);
rejects(fn()=>$service->report($client,$company,'Koçtaş','2026-10-01','2026-10-01'),404);
check($service->report($admin,$company,'Koçtaş','2026-10-01','2026-10-01')['available'],'Yönetici pasif mağaza geçmişi');
for($i=1;$i<=26;$i++){$item=$second;$item['offer_sku']='sku-'.$i;$item['quantity']=$i;$save($company,'order_koctas',$make('page-'.$i,'2026-10-03T10:00:00Z',$item));}
$pageOne=$service->report($admin,$company,'Koçtaş','2026-10-03','2026-10-03');$pageTwo=$service->report($admin,$company,'Koçtaş','2026-10-03','2026-10-03',1);
check(count($pageOne['products'])===25&&$pageOne['hasMore']&&count($pageTwo['products'])===1&&!$pageTwo['hasMore'],'Ürün sayfalama');
check(count($pageOne['topProducts'])===10&&array_column($pageOne['topProducts'],'netQuantity')===range(26,17),'İlk on satış adedine göre sıralanır');
check($pageOne['totals']===$pageTwo['totals']&&$pageOne['topProducts']===$pageTwo['topProducts'],'Sayfalama toplamları ve TOP 10 sırasını değiştirmez');
\Omnigo\DeliverySchema::install($db);
foreach([[$company,'one','Ankara'],[$company,'two','Diğer / Kontrol'],[$other,'two','İzmir']] as [$owner,$external,$city]){
    $db->run('INSERT INTO delivery_orders(company_id,provider,external_id,city,active,payload,source_hash,updated) VALUES(?,?,?,?,?,?,?,?)',
        [$owner,'Koçtaş',$external,$city,1,'private fixture','',gmdate('c')]);
}
$map=(new \Omnigo\SalesProvinceReport($db,$company))->report($admin,'2026-10-01','2026-10-01','Koçtaş');
check($map['totals']['orders']===2&&$map['cities']['Ankara']['orders']===1&&$map['unlocated']['orders']===1&&!isset($map['cities']['Bursa'])
    &&$map['cities']['Ankara']['channels']['Koçtaş']['turnoverCents']===30000&&!isset($map['cities']['İzmir']),
    'Harita satış, teslimat ili ve mağaza sınırını birlikte kullanmalı.');
check(!str_contains(json_encode($map),'Gizli alıcı')&&!str_contains(json_encode($map),'private fixture'),
    'Harita kişisel sipariş alanları taşımamalı.');
$historyMap=(new \Omnigo\SalesProvinceReport($db,$company))->report($admin,'2026-10-02','2026-10-03','Koçtaş',allHistory:true);
check($historyMap['from']==='2026-10-01'&&$historyMap['to']==='2026-10-03'&&$historyMap['totals']['orders']>$map['totals']['orders'],
    'Tüm geçmişte başlangıç tarihi seçili mağazanın ilk satışından gelmeli.');
\Omnigo\ShipmentSchema::install($db);
$cipher=\Omnigo\DeliveryCipher::withKey(str_repeat('s',32));
$shipmentPayload=$cipher->seal($company,'shipment:90',['orderNumber'=>'two','sourceDeliveryId'=>'two:package','deliveryAddress'=>'Gizli adres']);
$db->run('INSERT INTO shipment_entries(id,company_id,city,provider,month,payload,source_key,created,updated) VALUES(?,?,?,?,?,?,?,?,?)',
    [90,$company,'İzmir','Koçtaş','2026-10',$shipmentPayload,'verified-order-link',gmdate('c'),gmdate('c')]);
$matched=(new \Omnigo\SalesProvinceReport($db,$company,$cipher))->report($admin,'2026-10-01','2026-10-01','Koçtaş');
check($matched['unlocated']===null&&$matched['cities']['İzmir']['orders']===1&&!str_contains(json_encode($matched),'Gizli adres'),
    'Pazaryerine bağlı eski sevkiyat, yalnız kendi mağazasında ve kişisel adresi aktarmadan eşleşmeli.');
$payload=$cipher->seal($company,'order:Koçtaş:two',['city'=>'antalya','invoiceAddress'=>['city'=>'Bursa']]);
$db->run("UPDATE delivery_orders SET payload=? WHERE company_id=? AND provider='Koçtaş' AND external_id='two'",[$payload,$company]);
$routed=(new \Omnigo\SalesProvinceReport($db,$company,$cipher))->report($admin,'2026-10-01','2026-10-01','Koçtaş');
check($routed['cities']['Antalya']['orders']===1&&!isset($routed['cities']['İzmir'])&&!isset($routed['cities']['Bursa']),
    'Operasyon kontrolü bekleyen siparişin gerçek teslimat ili önceki sevkiyat ve fatura adresinden önce gelir.');
$legacy=$first;unset($legacy['products']);$legacy['externalId']='legacy';$save($company,'order_koctas',$legacy);
$result=$service->report($admin,$company,'Koçtaş','2026-10-01','2026-10-01');check($result['missingProductOrders']===1&&$result['topProducts']===[],'Eksik ürün aktarımı yanlış sıralama yayımlamaz');
$result=$service->report($admin,$company,'Koçtaş','2026-09-01','2026-10-01');check($result['partialHistory'],'Geçmiş kapsamı açıkça bildirilir');
$state['scanEnd']=$state['watermark'];$db->run("UPDATE records SET payload=? WHERE company_id=? AND kind='sync_koctas'",[json_encode($state),$company]);
check(!$service->report($admin,$company,'Koçtaş','2026-10-01','2026-10-01')['available'],'Yarım aktarım raporlanmaz');

$vizyona=$repo->createCompany('VİZYONA',['Koçtaş']);
$control=$repo->createCompany('Başka mağaza',['Koçtaş']);
$customer=['id'=>51,'role'=>'client','company_id'=>$vizyona];
$otherCustomer=[...$customer,'company_id'=>$control];
$grants=[];
foreach(['overview','overviewSales','overviewTop','analytics','orders','returns','shipments'] as $page){
    $grants[$page]=['view'=>true,'viewCancelledRecords'=>true,'viewReturnedRecords'=>true,'viewAfterCancellationTurnover'=>true,'viewCancelledStatus'=>true];
}
foreach([$vizyona,$control] as $store){
    $save($store,'sync_koctas',['startDate'=>'2026-11-01T00:00:00+03:00','watermark'=>'2026-12-15T23:59:59+03:00']);
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',
        [$store,json_encode(['workspacePolicy'=>['defaults'=>$grants]],JSON_THROW_ON_ERROR)]);
    $save($store,'order_koctas',$make('before-cutoff','2026-11-30T20:59:59Z',$line));
    $save($store,'order_koctas',$make('after-cutoff','2026-11-30T21:00:00Z',$line));
    $closed=$line;$closed['cancelations']=[['amount'=>300,'quantity'=>3]];$closed['refunds']=[];
    $save($store,'order_koctas',$make('fully-cancelled','2026-12-02T01:00:00+03:00',$closed));
}
$stored=$db->all("SELECT id,payload FROM records WHERE kind='order_koctas' ORDER BY id");
$reporting=new \Omnigo\ReportingService($db);
$decClock=new DateTimeImmutable('2026-12-15T23:59:59+03:00');
$visibleReport=static function(array $actor,int $store,string $from,string $to)use($reporting,$db,$decClock):array{
    $raw=$reporting->report($actor,$store,$from,$to,'Koçtaş',$decClock);
    return \Omnigo\CustomerSensitiveVisibility::financial($db,$actor,$store,$raw,salesAmounts:true,page:'analytics');
};
$older=$visibleReport($customer,$vizyona,'2026-11-30','2026-11-30');
check($older['totals']['turnoverCents']===20000&&$older['sensitiveVisibility']['cancellations'],'Kasımın tutarı ve mevcut izinleri değişmez.');
$december=$visibleReport($customer,$vizyona,'2026-12-01','2026-12-02');
check($december['totals']['turnoverCents']===60000&&$december['totals']['orders']===2&&$december['products'][0]['turnoverCents']===60000
    &&$december['series'][0]['days'][1]['turnoverCents']===30000&&$december['products'][0]['quantity']===6,
    'Aralık cirosuna tam iptaller dahil olur, toplam, günlük ve ürün rakamları eşleşir.');
check($december['sensitiveVisibility']===\Omnigo\CustomerTableVisibility::NONE
    &&!preg_match('/"(cancelCents|returnCents|salesTurnoverCents|netCents|cancelledTurnoverCents|salesOrders|cancelledOrders|returnedOrders|totalTurnoverCents|totalOrders)"/',json_encode($december,JSON_THROW_ON_ERROR)),
    'Önceden tanımlı yetki Aralıkta iptal veya iade bilgisini açamaz.');
$both=$visibleReport($customer,$vizyona,'2026-11-30','2026-12-02');
check($both['totals']['turnoverCents']===80000&&$both['products'][0]['turnoverCents']===80000,'Aylar arası toplam tarih sınırını uygular.');
$adminDecember=$visibleReport($admin,$vizyona,'2026-12-01','2026-12-02');
check($adminDecember['detailedTurnover']&&$adminDecember['totals']['turnoverCents']===60000
    &&$adminDecember['totals']['salesTurnoverCents']===20000&&$adminDecember['totals']['returnCents']===10000
    &&$adminDecember['totals']['cancelledOrders']===1&&$adminDecember['totals']['returnedOrders']===1,
    'Yönetici kesinti kırılımları korunur.');
$controlReport=$visibleReport($otherCustomer,$control,'2026-12-01','2026-12-02');
check($controlReport['totals']['turnoverCents']===20000&&$controlReport['sensitiveVisibility']['returns'],'Diğer mağaza eskisi gibi hesaplanır.');
$protectedMap=(new \Omnigo\SalesProvinceReport($db,$vizyona))->report($customer,'2026-12-01','2026-12-02','Koçtaş');
check($protectedMap['totals']['turnoverCents']===60000&&$protectedMap['totals']['orders']===2,'Harita da aynı brüt ciroyu kullanır.');
$closing=(new \Omnigo\MonthlyClosingReport($db))->report($customer,$vizyona,'2026-12',$decClock);
check($closing['fields']===['turnoverCents','orders']&&$closing['totals']['turnoverCents']===60000,'Ay kapanışı brüt ciro ve sipariş sayısını gösterir.');
$fullClosing=(new \Omnigo\MonthlyClosingReport($db))->report($admin,$vizyona,'2026-12',$decClock);
check($fullClosing['totals']['afterReturnsCents']===10000&&$fullClosing['totals']['returnedOrders']===1,'Yönetici ay kapanışında iade sonrası tutarı görür.');
$protectedSales=(new \Omnigo\MarketplaceSalesSummary($db))->dashboard($vizyona,[['name'=>'Koçtaş']],'2026-12',$decClock,
    customerView:true,protected:true);
check($protectedSales['currentMonthTurnoverCents']===60000,'Genel bakış cari ay tutarı ile eşleşir.');
check(!(new \Omnigo\CustomerPermissions($db,$vizyona))->allows($customer,'returns')
    &&(new \Omnigo\CustomerPermissions($db,$control))->allows($otherCustomer,'returns'),'İptal iade menüsü mağaza rolünden açılamaz.');
$overviewOnly=$grants;$overviewOnly['analytics']['view']=false;
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',
    [json_encode(['workspacePolicy'=>['defaults'=>$overviewOnly]],JSON_THROW_ON_ERROR),$vizyona]);
rejects(fn()=>(new \Omnigo\SalesProvinceReport($db,$vizyona))->report($customer,'2026-12-01','2026-12-02','Koçtaş'),403);
check($db->all("SELECT id,payload FROM records WHERE kind='order_koctas' ORDER BY id")===$stored,'Geçmiş ve yeni kaynak siparişler değiştirilmedi.');
echo "Satış analizi: tarih sınırları, tutarlar, adetler, firma yalıtımı, eksik veri ve TOP 10 geçti.\n";

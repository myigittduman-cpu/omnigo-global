<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliverySchema,ShipmentSchema,NotificationSchema,RecentOrderSchema,DeliveryCipher,DeliveryRepository,IntegrationVault,RecentOrderReader,FrequentOrderAdapter,N11ReadClient,MarketplaceReadClient,OrderList,OrderDetails,ShipmentOrderIngestor,SyncFailure,RecentOrderSummary,RecentOrderStore,SyncQueue};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));DeliverySchema::install($db);ShipmentSchema::install($db);NotificationSchema::migrate($db);RecentOrderSchema::install($db);RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Firma'),(2,'Diğer')");$path=tempnam(sys_get_temp_dir(),'recent-');file_put_contents($path,random_bytes(32));
try{
 $vault=new IntegrationVault($db,$path);$cipher=new DeliveryCipher($path);$deliveries=new DeliveryRepository($db,$cipher);ShipmentOrderIngestor::activate($db,1,time()-3600);
 $config=['enabled'=>true,'revision'=>'test-revision','apiKey'=>'test','apiSecret'=>'test','startDate'=>date('Y-m-01'),'vendorId'=>'123'];foreach(['n11','idefix','pazarama'] as $provider)$vault->save(1,$config,$provider);
 $history=new class implements \Omnigo\ScheduledReadAdapter{public int $calls=0;public function nextDelay():int{return 900;}public function syncReadOnly(int $company,int $deadline):void{$this->calls++;}};
 $created=gmdate('c',time()-60);$n=['id'=>10,'orderNumber'=>'101','sellerId'=>123,'shipmentPackageStatus'=>'Created','customerfullName'=>'Müşteri','shippingAddress'=>['fullName'=>'Farklı Alıcı','city'=>'Ankara','district'=>'Çankaya','address'=>'Teslimat adresi','gsm'=>'05000000000'],'packageHistories'=>[['status'=>'Created','createdDate'=>(time()-60)*1000]],'lines'=>[['orderLineId'=>100,'productId'=>900,'productName'=>'Test ürün','stockCode'=>'S-1','quantity'=>1,'sellerInvoiceAmount'=>'123.45','orderItemLineItemStatusName'=>'Created']]];
 $rate=false;$calls=0;$reader=new RecentOrderReader(n11:new N11ReadClient(function($url)use(&$rate,&$calls,$n){$calls++;parse_str(parse_url($url,PHP_URL_QUERY),$q);check($q['endDate']-$q['startDate']<14*86400000,'n11 pencere sınırı');return $rate?['status'=>429,'retryAfter'=>180]:['status'=>200,'body'=>json_encode(['page'=>0,'totalPages'=>1,'content'=>[$n]])];}));
 $adapter=new FrequentOrderAdapter($db,$vault,'n11',$deliveries,$history,$reader);$adapter->syncReadOnly(1,time()+40);
 $scope=['from'=>date('Y-m-01'),'to'=>date('Y-m-d')];$admin=['role'=>'admin'];$orders=new OrderList($db,new OrderDetails($db,$cipher));$list=$orders->listing($admin,1,$scope);
 check($list['total']===1&&$list['items'][0]['id']<0,'Yeni sipariş finans taraması bitmeden listede');check(count($deliveries->listing(1,'Ankara','n11','all',0)['items'])===1,'Teslimat aynı işlemde');check($db->one('SELECT COUNT(*) n FROM shipment_entries')['n']===1,'Sevkiyat aynı işlemde');
 $id=$list['items'][0]['id'];$detail=(new OrderDetails($db,$cipher))->detail($admin,1,$id);check($detail['packages'][0]['recipientName']==='Farklı Alıcı','Yeni kaydın ayrıntısı ve alıcı eşleşmesi');
 check($orders->listing($admin,2,$scope)['total']===0,'Yeni indeks firma izolasyonu');
 try{(new OrderDetails($db,$cipher))->detail($admin,2,$id);throw new RuntimeException('Firma sızdı');}catch(\Omnigo\HttpError $e){check($e->getCode()===404,'Ayrıntı izolasyonu');}
 try{$adapter->syncReadOnly(1,time()+40);throw new RuntimeException('Erken API çağrısı');}catch(\Omnigo\ProviderRequestDeferred $e){check($e->retryAt>time()&&$calls===1,'Dakikadan önce kaynağa istek atılmaz');}
 $reset=function(string $provider='n11')use($db){$r=$db->one('SELECT id,payload FROM records WHERE company_id=1 AND kind=?',['sync_'.$provider]);$s=json_decode($r['payload'],true);$s['recentOrders']['nextRequestAt']=0;$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($s),$r['id']]);};
 $reset();$adapter->syncReadOnly(1,time()+40);check($history->calls===1,'Finans geçmişi her dakikada baştan okunmaz');check($orders->listing($admin,1,$scope)['items'][0]['id']===$id&&$db->one('SELECT COUNT(*) n FROM shipment_entries')['n']===1,'Tekrar kimliği korur ve satır çoğaltmaz');
 $arrival=$db->one('SELECT payload FROM recent_orders WHERE id=?',[-$id]);$payload=json_decode($arrival['payload'],true);check(!str_contains($arrival['payload'],'05000000000')&&!str_contains($arrival['payload'],'Alıcı'),'Yeni indeks kişisel bilgileri açık saklamaz');
 $db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(1,'order_n11',?,?)",[$arrival['payload'],gmdate('c')]);$list=$orders->listing($admin,1,$scope);check($list['total']===1&&$list['items'][0]['id']>0,'Tam finans yayını ile yeni indeks tekilleştirilir');
 $reset();$rate=true;$before=$db->one("SELECT payload FROM records WHERE kind='sync_n11'")['payload'];try{$adapter->syncReadOnly(1,time()+40);throw new RuntimeException('429 reddedilmedi');}catch(SyncFailure $e){check($e->retryAfter===180,'Kaynak Retry-After korunur');}check($db->one("SELECT payload FROM records WHERE kind='sync_n11'")['payload']===$before,'Başarısız sayfa imleci ilerletmez');
 $unit=\Omnigo\N11SalesMapper::package($n);$split=$unit;$split['status']='Unpacked';check(RecentOrderSummary::combine('n11',[$split])===null,'Bölünen n11 paketi bekler');check(RecentOrderSummary::combine('n11',[$split,$unit])['orders']===1,'Yeni paket tamamlanınca tek sipariş');
 $i=['id'=>20,'vendorId'=>123,'orderNumber'=>'I-101','orderDate'=>$created,'status'=>'created','customerContactName'=>'Müşteri','discountedTotalPrice'=>'123.45','shippingAddress'=>['fullName'=>'Alıcı','phone'=>'05000000000','city'=>'Ankara','county'=>'Çankaya','fullAddress'=>'Adres'],'items'=>[['id'=>201,'currency'=>'TRY','productName'=>'Test ürün','discountedTotalPrice'=>'123.45']]];
 $ireader=new RecentOrderReader(marketplace:new MarketplaceReadClient(fn()=>['status'=>200,'body'=>json_encode(['items'=>[$i],'currentPage'=>1,'pageCount'=>1])]));
 (new FrequentOrderAdapter($db,$vault,'idefix',$deliveries,$history,$ireader))->syncReadOnly(1,time()+40);check($orders->listing($admin,1,$scope)['total']===2,'idefix siparişi anında listede');
 $mapped=\Omnigo\IdefixOrderMapper::map($i);$duplicate=$mapped['order'];$duplicate['packageId']='21';check(RecentOrderSummary::combine('idefix',[$mapped['order'],$duplicate])===null,'Bölünme sırasında aynı ürün iki kez sayılmaz');
 $row=$db->one("SELECT id,payload,version FROM records WHERE kind='sync_idefix'");$state=json_decode($row['payload'],true);$bad=$mapped;$bad['delivery']['externalId']='';$bad['order']['externalId']='ROLLBACK';
 try{(new RecentOrderStore($db,$deliveries))->commit(1,'idefix',$config,$row,$state,[['unit'=>$bad['order'],'delivery'=>$bad['delivery']]],$vault);throw new RuntimeException('Hata bekleniyordu');}catch(SyncFailure){}
 check(!$db->one("SELECT id FROM recent_orders WHERE external_id='ROLLBACK'"),'Teslimat hatası sipariş indeksini de geri alır');
 $queue=new SyncQueue($db,['n11'=>$adapter]);$db->run("INSERT INTO jobs(company_id,provider,next_run) VALUES(1,'n11',0),(1,'Pazarama',0)");$queue->runOne(null,['n11'],time()+40);$job=$db->one("SELECT * FROM jobs WHERE provider='n11'");check($job['state']==='pending'&&$job['next_run']>=time()+175,'429 geri çekilme kuyrukta');check($db->one("SELECT attempts FROM jobs WHERE provider='Pazarama'")['attempts']===0,'Pazaryeri işçileri birbirinin işini almaz');
 $r=$db->one("SELECT id,payload FROM records WHERE kind='sync_n11'");$s=json_decode($r['payload'],true);$s['recentOrders']['nextRequestAt']=0;$s['recentOrders']['historyNextAt']=0;$db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($s),$r['id']]);
 $slowReader=new RecentOrderReader(n11:new N11ReadClient(function()use($n){sleep(1);return ['status'=>200,'body'=>json_encode(['page'=>0,'totalPages'=>1,'content'=>[$n]])];}));
 $batch=new \Omnigo\FinancialRefreshBatch($db,'n11',$history,fn(int $seconds)=>null);
 (new FrequentOrderAdapter($db,$vault,'n11',$deliveries,$batch,$slowReader))->syncReadOnly(1,time()+40);
 $s=json_decode($db->one("SELECT payload FROM records WHERE kind='sync_n11'")['payload'],true)['recentOrders'];
 check($s['historyNextAt']===$s['nextRequestAt'],'Yavaş sipariş yanıtı finans taramasını bir sonraki dakikaya atlatmaz');
 $record=$db->one("SELECT id,payload FROM records WHERE kind='sync_n11'");
 $state=json_decode($record['payload'],true);
 $state['recentOrders']['nextRequestAt']=0;$state['recentOrders']['historyNextAt']=0;
 $db->run('UPDATE records SET payload=? WHERE id=?',[json_encode($state),$record['id']]);
 $rate=false;
 $limitedHistory=new class implements \Omnigo\ScheduledReadAdapter {
     public int $calls=0;
     public function nextDelay():int{return 60;}
     public function syncReadOnly(int $company,int $deadline):void{$this->calls++;throw new SyncFailure(429,480);}
 };
 $limitedBatch=new \Omnigo\FinancialRefreshBatch($db,'n11',$limitedHistory);
 $limitedAdapter=new FrequentOrderAdapter($db,$vault,'n11',$deliveries,$limitedBatch,$reader);
 try{$limitedAdapter->syncReadOnly(1,time()+40);throw new RuntimeException('Finans hız sınırı kayboldu');}
 catch(SyncFailure $e){check($e->httpStatus===429&&$e->retryAfter===480,'Finans hız sınırı ortak kuyruğa iletilir');}
 $recent=json_decode($db->one("SELECT payload FROM records WHERE kind='sync_n11'")['payload'],true)['recentOrders'];
 check(!empty($recent['historyBackoff'])&&$recent['historyNextAt']>=time()+475,'Finans taraması ayrı bekleme süresini kaydeder');
 $reset();$callsBefore=$calls;$limitedAdapter->syncReadOnly(1,time()+40);
 check($calls===$callsBefore+1&&$limitedHistory->calls===1,'Sonraki sipariş kontrolü bekleyen finans taramasını tekrar çağırmaz');
 echo "Hızlı sipariş: atomik üç menü, erken yayın, şirket sınırı, ayrıntılar, tekrarsızlık, finans geçişi, bölünen paketler, hız sınırı, Retry-After, ortak çevrim saati ve işçi ayrımı geçti.\n";
}finally{unlink($path);}

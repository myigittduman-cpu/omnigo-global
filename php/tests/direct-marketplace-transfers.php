<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceConnections,DirectMarketplaceHealth,DirectMarketplaceReadClient,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,DirectMarketplaceTransfers,HttpError,InventoryRead,InventorySchema,OrderList,ProviderRequestGate,RecentOrderSchema,SyncQueue};

function ensure(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
RecentOrderSchema::install($db);
InventorySchema::install($db);
ProviderRequestGate::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(1,?)',[gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'omnigo-transfer-');
file_put_contents($key,random_bytes(32));
try{
    $store=new DirectMarketplaceStore($db,$key);
    $settings=new DirectMarketplaceConnections($db,$store);
    $transfer=new DirectMarketplaceTransfers($db,$store);
    $actor=['id'=>1,'role'=>'admin'];
    $config=[
        'amazontr'=>['clientId'=>'example-client','clientSecret'=>'example-secret','refreshToken'=>'example-refresh','sellerId'=>'ASELLER001'],
        'ciceksepeti'=>['sellerId'=>'231','apiKey'=>'example-flowers','environment'=>'production'],
        'mediamarkt'=>['apiHost'=>'https://mediamarktsaturn.mirakl.net','shopId'=>'42','apiKey'=>'example-media'],
    ];
    foreach($config as $provider=>$fields){
        try{$settings->saveAndSchedule(1,$provider,$fields+['version'=>0],$actor);throw new RuntimeException('Önce mağaza tanımı gerekli.');}
        catch(HttpError $error){ensure($error->getCode()===409,'Mağaza ekle adımı atlanmamalı.');}
        $settings->saveStore(1,$provider,['action'=>'add','storeName'=>'Test A','version'=>0],$actor);
        $saving=$settings->saveAndSchedule(1,$provider,$fields+['version'=>1],$actor);
        ensure($saving['transfer']['orders']['state']==='pending'&&$saving['transfer']['stock']['state']==='pending','Canlı bağlantı kaydedilince iki okuma görevi sıraya girmeli.');
        $transfer->start(1,$provider,2,$actor);
        $transfer->start(1,$provider,2,$actor);
    }
    ensure(count($db->all('SELECT id FROM jobs'))===6,'Her mağaza ve pazaryeri için tek sipariş ve tek stok görevi oluşmalı.');
    $settings->saveStore(2,'ciceksepeti',['action'=>'add','storeName'=>'Test B','version'=>0],$actor);
    $sandbox=$settings->saveAndSchedule(2,'ciceksepeti',array_replace($config['ciceksepeti'],['environment'=>'sandbox'])+['version'=>1],$actor);
    ensure($sandbox['configured']&&$sandbox['transfer']['orders']['state']==='idle','Test anahtarı kaydedilirken canlı okuma başlamamalı.');
    $disclosure=new Omnigo\MarketplaceCredentialDisclosure($db,$key);
    ensure($disclosure->read(1,'ciceksepeti')===$config['ciceksepeti'],'Yalnız seçilen pazaryerinin API alanları dönmeli.');
    ensure($disclosure->read(2,'ciceksepeti')['environment']==='sandbox','API bilgileri mağazaya bağlı olmalı.');
    try{$disclosure->read(2,'mediamarkt');throw new RuntimeException('Başka mağazanın API bilgileri gösterilmemeli.');}
    catch(HttpError $error){ensure($error->getCode()===404,'Kayıtlı bağlantı yoksa bilgi döndürülmemeli.');}
    $testVault=new Omnigo\IntegrationVault($db,$key);
    $testVault->save(2,['apiKey'=>'fixture-key','apiSecret'=>'fixture-secret','revision'=>'internal-only'],'n11');
    ensure(array_keys($disclosure->read(2,'n11'))===['apiKey','apiSecret'],'Arka plan alanları API bilgilerine eklenmemeli.');
    try{$transfer->start(2,'ciceksepeti',2,$actor);throw new RuntimeException('Test kayıtları canlı aktarım kuyruğuna girmemeli.');}
    catch(HttpError $error){ensure($error->getCode()===409,'Test ortamı ayrımı korunmalı.');}
    $requests=[];
    $reader=new DirectMarketplaceReadClient(function(string $url,array $headers,int $deadline,?string $body)use(&$requests): array{
        $path=parse_url($url,PHP_URL_PATH);
        parse_str(parse_url($url,PHP_URL_QUERY)??'',$query);
        $requests[]=[$path,$query];
        if($path==='/auth/o2/token')return ['access_token'=>'example-token'];
        if($path==='/orders/2026-01-01/orders'){
            ensure($query['marketplaceIds']==='A33AVAJ2PDY3EV','Amazon Türkiye kimliği kullanılmalı.');
            return ['orders'=>[['orderId'=>'A-1','createdTime'=>'2026-11-30T10:59:00Z','salesChannel'=>['marketplaceId'=>'A33AVAJ2PDY3EV'],
                'fulfillment'=>['fulfillmentStatus'=>'UNSHIPPED'],'proceeds'=>['grandTotal'=>['amount'=>'14.99','currencyCode'=>'TRY']],
                'orderItems'=>[['orderItemId'=>'A-line','product'=>['sellerSku'=>'A-SKU','title'=>'Amazon ürün'],'quantityOrdered'=>1]]]]];
        }
        if(str_starts_with($path,'/listings/')){
            ensure(str_ends_with($path,'/ASELLER001'),'Gerçek satıcı kimliği listede kullanılmalı.');
            return ['items'=>[
                ['sku'=>'A-SKU','summaries'=>[['marketplaceId'=>'A33AVAJ2PDY3EV','itemName'=>'Amazon ürün','status'=>['BUYABLE']]],'fulfillmentAvailability'=>[['fulfillmentChannelCode'=>'DEFAULT','quantity'=>4]]],
                ['sku'=>'A-FBA','summaries'=>[['marketplaceId'=>'A33AVAJ2PDY3EV','itemName'=>'Amazon depo ürünü','status'=>['BUYABLE'],'fnSku'=>'FBA-101']]],
            ]];
        }
        if($path==='/fba/inventory/v1/summaries'){
            ensure($query['sellerSkus']==='A-FBA','Depo stoğu yalnız ilgili satıcı koduna bağlanmalı.');
            return ['payload'=>['inventorySummaries'=>[['sellerSku'=>'A-FBA','inventoryDetails'=>['fulfillableQuantity'=>2]]]]];
        }
        if($path==='/api/v1/Order/GetOrders'){
            $page=json_decode($body,true,64,JSON_THROW_ON_ERROR)['page'];
            $lines=$page===0?range(1,50):[51];
            return ['orderListCount'=>51,'supplierOrderListWithBranch'=>array_map(static fn($line)=>[
                'orderId'=>800,'orderItemId'=>$line,'orderCreateDate'=>'30/11/2026','orderCreateTime'=>'15:07',
                'orderItemStatusId'=>7,'code'=>'CS-'.$line,'name'=>'Çiçeksepeti ürün','quantity'=>1,
            ],$lines)];
        }
        if($path==='/api/v1/Products'){
            ensure($query['Page']==='1','Çiçeksepeti kataloğu birinci sayfadan başlamalı.');
            return ['totalCount'=>1,'products'=>[['productCode'=>'CS-P','productName'=>'Çiçeksepeti ürün','stockCode'=>'CS-1','StockQuantity'=>0,'isActive'=>true]]];
        }
        ensure($query['shop_id']==='42'&&in_array('Authorization: example-media',$headers,true),'Mirakl isteği seçili mağazayla sınırlanmalı.');
        if($path==='/api/offers')return ['total_count'=>1,'offers'=>[['offer_id'=>99,'shop_sku'=>'MM-SKU','product_title'=>'MediaMarkt ürün','quantity'=>7,'active'=>true]]];
        ensure($path==='/api/orders','Beklenmeyen pazaryeri isteği.');
        return ['total_count'=>1,'orders'=>[['order_id'=>'M-1','created_date'=>'2026-11-30T10:00:00Z','order_state'=>'SHIPPED','currency_iso_code'=>'TRY','total_price'=>30,
            'order_lines'=>[['order_line_id'=>'M-line','offer_sku'=>'MM-SKU','product_title'=>'MediaMarkt ürün','quantity'=>2]]]]];
    });
    $run=static function(string $provider,string $type)use($db,$store,$reader): void{
        $job=DirectMarketplaceTransfers::jobs($provider)[$type];
        $db->run('UPDATE jobs SET next_run=0 WHERE company_id=1 AND provider=?',[$job]);
        $queue=new SyncQueue($db,[$job=>new DirectMarketplaceSyncAdapter($db,$store,$provider,$type,$reader)]);
        ensure($queue->runOne(null,[$job],time()+30),'Sıradaki pazaryeri görevi çalışmalı.');
        $error=$db->one('SELECT error FROM jobs WHERE company_id=1 AND provider=?',[$job])['error'];
        ensure($error===null,'Aktarım başarısız: '.$job.' '.$error);
    };
    foreach(array_keys($config) as $provider){$run($provider,'orders');$run($provider,'stock');}
    $run('ciceksepeti','orders');
    ensure(count($db->all('SELECT id FROM recent_orders WHERE company_id=1'))===3,'Her pazaryerinden bir sipariş saklanmalı.');
    $flower=$db->one("SELECT payload FROM recent_orders WHERE company_id=1 AND provider='ciceksepeti'");
    ensure(count(json_decode($flower['payload'],true)['products'])===51,'Çiçeksepeti aynı siparişin sayfalardaki satırlarını birleştirmeli.');
    $quantities=array_column($db->all('SELECT sku,source_quantity FROM inventory_listings WHERE company_id=1'),'source_quantity','sku');
    ksort($quantities);
    ensure($quantities===['A-FBA'=>2,'A-SKU'=>4,'CS-1'=>0,'MM-SKU'=>7],'Doğrulanmış sıfır, satıcı stoğu ve FBA stoğu ayrılmalı.');
    ensure($transfer->status(1,'ciceksepeti')['orders']['lastSuccessAt']!==null,'Başarılı aktarımın durumu okunabilmeli.');
    ensure(count($db->all("SELECT preference_key FROM application_preferences WHERE preference_key LIKE 'direct_sync:1:%'"))===6,'Kuyruk ilerlemesi MySQL kayıt türleri enum alanına bağlı olmamalı.');
    $health=new DirectMarketplaceHealth($db,$store);
    $cards=array_column($health->cards(1,'Test A'),null,'channel');
    ensure($cards['Çiçeksepeti']['status']==='ready'&&$cards['Çiçeksepeti']['services']['catalog']['status']==='ready','Kart gerçek sipariş ve stok durumunu göstermeli.');
    $settings->changeVisibilityOrConnection(1,'ciceksepeti',['action'=>'hide','version'=>2],$actor);
    ensure(!in_array('Çiçeksepeti',array_column($health->cards(1,'Test A'),'channel'),true),'Gizlenen bağlantı kartı görünmemeli.');
    ensure($transfer->status(1,'ciceksepeti')['orders']['lastSuccessAt']!==null,'Kartı gizlemek aktarımı durdurmamalı.');
    ensure(count($health->transfers(2))===1,'Aktarım özeti yalnız seçili mağazayı göstermeli.');
    $productFile=(new Omnigo\FileCenterProducts($db,$store))->listing(1,0,'MM-SKU');
    ensure(in_array('MediaMarkt Türkiye',array_column($productFile['providers'],'name'),true),'Dosya Merkezi Stok Kartları üzerindeki MediaMarkt kataloğunu göstermeli.');
    ensure(!in_array('Çiçeksepeti',array_column($productFile['providers'],'name'),true),'Gizlenen kataloğun sütunu gösterilmemeli.');
    $orders=(new OrderList($db))->listing($actor,1,['from'=>'2026-11-01','to'=>'2026-11-30','provider'=>'mediamarkt']);
    ensure($orders['total']===1&&$orders['items'][0]['externalId']==='M-1','MediaMarkt sipariş ekranında filtrelenebilmeli.');
    $stock=(new InventoryRead($db))->listing(1,filter:'stocked',provider:'MediaMarkt Türkiye');
    ensure($stock['total']===1&&in_array('MediaMarkt Türkiye',$stock['providers'],true),'MediaMarkt güncel stok görünümünde filtrelenebilmeli.');
    ensure(!$db->all('SELECT id FROM recent_orders WHERE company_id=2'),'Siparişler başka mağazaya taşınmamalı.');
    $settings->changeVisibilityOrConnection(1,'mediamarkt',['action'=>'disconnect','version'=>2],$actor);
    ensure($transfer->status(1,'mediamarkt')['stock']['state']==='idle','Bağlantı kalkınca yalnız o pazaryerinin kuyruğu durmalı.');
    ensure(count($db->all('SELECT id FROM recent_orders WHERE company_id=1'))===3,'Bağlantı kalkınca önceki siparişler korunmalı.');
    echo "Üç pazaryerinde sipariş, stok, sayfalama, test ortamı ve mağaza ayrımı geçti.\n";
}finally{unlink($key);}

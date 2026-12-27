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
    $jobs=array_column($db->all('SELECT provider FROM jobs WHERE company_id=1'),'provider');
    ensure(count($jobs)===19&&count(array_unique($jobs))===19&&in_array('Amazon Türkiye Sipariş Mutabakatı',$jobs,true),'Her uygun okuma görevi yalnız bir kez sıraya girmeli.');
    $cancel=\Omnigo\DirectMarketplaceServicePage::parse('amazontr','requests',['orders'=>[[
        'orderId'=>'100-1234567-1234567','salesChannel'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY],
        'orderItems'=>[
            ['orderItemId'=>'10','cancellation'=>['cancellationRequest'=>['requester'=>'BUYER']]],
            ['orderItemId'=>'11','cancellation'=>['cancellationExecution'=>['cancelledBy'=>'MERCHANT']]],
            ['orderItemId'=>'12'],
        ],
    ]]],0);
    ensure(array_column($cancel['items'],'status')===['requested','executed'],'Amazon yalnız kaynakta bulunan iptal kayıtlarını alır.');
    ensure(array_column($cancel['items'],'kind')===['cancellation','cancellation'],'Amazon iptali iade kaydına dönüştürülmemeli.');
    $amazonMovement=['transactionId'=>'finance-1','postedDate'=>'2026-12-06T10:00:00Z','transactionStatus'=>'RELEASED',
        'sellingPartnerMetadata'=>['marketplaceId'=>DirectMarketplaceReadClient::AMAZON_TURKEY],
        'totalAmount'=>['currencyCode'=>'TRY','currencyAmount'=>'-10.35']];
    $amazonFinance=\Omnigo\DirectMarketplaceFinance::page('amazontr',['payload'=>['transactions'=>[$amazonMovement]]],[]);
    ensure($amazonFinance['items'][0]['netCents']===-1035&&$amazonFinance['items'][0]['expectedDate']==='',
        'Amazon finans hareketi işaretli kuruş olarak alınır, ödeme tarihi varsayılmaz.');
    $mirakl=['id'=>'bill-1','shop_id'=>42,'currency_iso_code'=>'TRY','date_created'=>'2026-12-06T10:00:00Z',
        'amount_transferred_to_seller'=>'60.10','pay_out'=>['state'=>'PAID','transaction_date'=>'2026-12-06T11:00:00Z']];
    $mediaFinance=\Omnigo\DirectMarketplaceFinance::page('mediamarkt',['data'=>[$mirakl]],$config['mediamarkt']);
    ensure($mediaFinance['items'][0]['netCents']===6010&&$mediaFinance['items'][0]['state']==='sent',
        'MediaMarkt ödeme bildirimi tutarı banka tahsilatına çevrilmez.');
    $forecastDay=(new DateTimeImmutable('tomorrow',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
    $financeKey=DirectMarketplaceSyncAdapter::stateKey(1,'mediamarkt','finance');
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$financeKey,json_encode([
        'connectionVersion'=>$store->version(1,'mediamarkt'),'lastCompletedAt'=>gmdate('c'),
        'finance'=>['items'=>[[...$mediaFinance['items'][0],'expectedDate'=>$forecastDay,'state'=>'pending']]],
    ]),time()]);
    $forecast=\Omnigo\DirectMarketplaceFinance::upcoming($db,1,['MediaMarkt Türkiye'],$forecastDay);
    ensure(($forecast[0]['amountCents']??null)===6010&&$forecast[0]['verification']==='estimated','Tarihli bekleyen ödeme kaynaktan takvime aktarılır.');
    ensure(\Omnigo\DirectMarketplaceFinance::upcoming($db,2,['MediaMarkt Türkiye'],$forecastDay)===[],'Finans tahmini farklı mağazaya geçmemeli.');
    $db->run('DELETE FROM application_preferences WHERE preference_key=?',[$financeKey]);
    try{
        \Omnigo\DirectMarketplaceFinance::page('mediamarkt',['data'=>[[...$mirakl,'shop_id'=>43]]],$config['mediamarkt']);
        throw new RuntimeException('Başka mağaza finans verisi reddedilmeli.');
    }catch(\Omnigo\SyncFailure $error){ensure($error->httpStatus===403,'Başka mağaza finans verisi reddedilmeli.');}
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
    $mediaOfferActive=true;
    $mediaDraftActive=false;
    $flowersStatus='PASİF';
    $reader=new DirectMarketplaceReadClient(function(string $url,array $headers,int $deadline,?string $body)use(&$requests,&$mediaOfferActive,&$mediaDraftActive,&$flowersStatus): array{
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
            return ['numberOfResults'=>2,'items'=>[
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
            return ['totalCount'=>1,'products'=>[['productCode'=>'CS-P','productName'=>'Çiçeksepeti ürün','stockCode'=>'CS-1',
                'StockQuantity'=>0,'isActive'=>true,'productStatusType'=>$flowersStatus,'salesPrice'=>125.50]]];
        }
        if($path==='/api/v1/sellerquestions'){
            ensure($query['Page']==='1'&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$query['CreateStartDate'])===1,'Ürün sorularının sayfa ve tarih filtresi kullanılmalı.');
            return ['hasNextPage'=>false,'items'=>[['id'=>801,'answered'=>false,'question'=>'Kurulum var mı?',
                'questionDate'=>gmdate('c',time()-60),'product'=>['code'=>'CS-1','name'=>'Çiçeksepeti ürün']]]];
        }
        if($path==='/api/v1/chats'){
            ensure($query['ChatType']==='1','Yalnız sipariş konuşmaları okunmalı.');
            return ['hasNextPage'=>false,'items'=>[['chatId'=>802,'chatType'=>1,'isActive'=>true,'canSendMessage'=>true,
                'messages'=>[['senderType'=>1,'message'=>'Sipariş ne zaman gelir?','createdOn'=>gmdate('c',time()-30)]]]]];
        }
        if($path==='/api/v1/Order/getcanceledorders'){
            $input=json_decode($body??'',true,64,JSON_THROW_ON_ERROR);
            ensure($query===[]&&$input['page']===0&&$input['pageSize']===50
                &&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$input['cancellationStartDate'])===1,
                'İptal ve iadelerin tarihleri ve sayfa bilgisi JSON gövdesinde gönderilmeli.');
            return ['orderItemList'=>[['orderId'=>800,'orderItemId'=>1,'cancelType'=>1,'orderItemCancelStatus'=>'Bayi Onay',
                'cancellationDate'=>gmdate('c',time()-60),'supplierProductCode'=>'CS-1']]];
        }
        ensure($query['shop_id']==='42'&&in_array('Authorization: example-media',$headers,true),'Mirakl isteği seçili mağazayla sınırlanmalı.');
        if($path==='/api/returns'){
            if(empty($query['page_token']))return ['next_page_token'=>'media-next','data'=>[[
                'id'=>'R-1','order_id'=>'M-1','state'=>'WAITING_ACCEPTANCE','date_created'=>gmdate('c',time()-60),
                'return_lines'=>[['order_line_id'=>'M-line','quantity'=>1,'reason_code'=>'test']],
            ]]];
            ensure($query['page_token']==='media-next','Mirakl iade sayfaları kaynak imleciyle ilerlemeli.');
            return ['data'=>[]];
        }
        if($path==='/api/offers')return ['total_count'=>2,'offers'=>[
            ['offer_id'=>99,'shop_sku'=>'MM-SKU','product_title'=>'MediaMarkt ürün','quantity'=>$mediaOfferActive?7:0,'active'=>$mediaOfferActive],
            ['offer_id'=>100,'shop_sku'=>'MM-DRAFT','product_title'=>'MediaMarkt ikinci ürün','quantity'=>$mediaDraftActive?3:0,'active'=>$mediaDraftActive,'price'=>129.95,'currency_iso_code'=>'TRY'],
        ]];
        ensure($path==='/api/orders','Beklenmeyen pazaryeri isteği.');
        return ['total_count'=>1,'orders'=>[['order_id'=>'M-1','created_date'=>'2026-11-30T10:00:00Z','order_state'=>'SHIPPED','currency_iso_code'=>'TRY','total_price'=>30,
            'order_lines'=>[['order_line_id'=>'M-line','offer_sku'=>'MM-SKU','product_title'=>'MediaMarkt ürün','quantity'=>2]]]]];
    });
    $run=static function(string $provider,string $type)use($db,$store,$reader): void{
        $job=DirectMarketplaceTransfers::allJobs($provider)[$type];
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
    $inventory=new InventoryRead($db);
    foreach(['A-SKU'=>'Amazon Türkiye','CS-1'=>'Çiçeksepeti','MM-SKU'=>'MediaMarkt Türkiye'] as $sku=>$label){
        $cards=$inventory->listing(1,$sku,filter:'all',provider:$label)['items'];
        ensure(count($cards)===1&&$cards[0]['listedOn']===[$label],'Pazaryeri filtresi ve stok kartı rozeti aynı doğrulanmış ilanı kullanmalı.');
        ensure($inventory->listing(2,$sku,filter:'all',provider:$label)['items']===[],'Pazaryeri rozeti farklı mağazada görünmemeli.');
    }
    ensure($inventory->listing(1,'MM-DRAFT',filter:'all')['items']===[],'İlk kez görülen satışa kapalı MediaMarkt teklifi kart açmamalı.');
    $mediaKey=DirectMarketplaceSyncAdapter::stateKey(1,'mediamarkt','stock');
    $mediaProof=static function()use($db,$mediaKey):?array{
        $row=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$mediaKey]);
        return json_decode($row['preference_value'],true,64,JSON_THROW_ON_ERROR)['catalogActiveCoverage']??null;
    };
    ensure($mediaProof()===null,'An active offer without a verified price must keep the list partial.');
    $flowerCard=$inventory->listing(1,'CS-1',filter:'all')['items'][0];
    ensure($flowerCard['marketplaceStocks'][0]['saleActive']===false&&$flowerCard['marketplaceStocks'][0]['quantity']===0,
        'Fiesta yanıtındaki PASİF durumu, isActive=true alanından öncelikli olmalı.');
    ensure($inventory->productDetail(1,$flowerCard['key'])['items'][0]['marketplaceStocks'][0]['offerPriceCents']===12550,
        'Çiçeksepeti fiyatı bilinen para biriminde kuruş olarak kaydedilmeli.');
    ensure($transfer->status(1,'ciceksepeti')['orders']['lastSuccessAt']!==null,'Başarılı aktarımın durumu okunabilmeli.');
    ensure(count($db->all("SELECT preference_key FROM application_preferences WHERE preference_key LIKE 'direct_sync:1:%'"))===6,'Kuyruk ilerlemesi MySQL kayıt türleri enum alanına bağlı olmamalı.');
    $run('ciceksepeti','productQuestions');
    $run('ciceksepeti','productQuestions');
    $run('ciceksepeti','orderQuestions');
    ensure(count($db->all("SELECT id FROM inbox_threads WHERE company_id=1 AND provider='ciceksepeti'"))===2,'Ürün ve sipariş soruları yinelenmeden kaydedilmeli.');
    $run('ciceksepeti','requests');
    $run('mediamarkt','requests');
    ensure(!DirectMarketplaceHealth::requestSnapshot($db,1,'mediamarkt'),'Eksik sayfa sonuçları yayımlanmamalı.');
    $run('mediamarkt','requests');
    $returns=new Omnigo\ReturnRequestList($db);
    $media=$returns->listing($actor,1,['provider'=>'mediamarkt']);
    ensure($media['total']===1&&$media['items'][0]['group']==='pending','Mirakl iadesi var olan ekranda gerçek durumuyla görünmeli.');
    $flowerRequests=$returns->listing($actor,1,['provider'=>'ciceksepeti','type'=>'cancellation'],includeCancellations:true);
    ensure($flowerRequests['total']===1&&$flowerRequests['items'][0]['group']==='approved','Çiçeksepeti iptali iade olarak gösterilmemeli.');
    ensure(!DirectMarketplaceHealth::requestSnapshot($db,2,'mediamarkt'),'Talepler mağazalar arasında aktarılmamalı.');
    $questionSources=array_column(Omnigo\InboxQuestionFilters::directSources($db,1,$store),'status','key');
    ensure($questionSources===['amazontr'=>'unsupported','ciceksepeti'=>'available','mediamarkt'=>'available'],
        'Pazaryeri sorusu seçiminde her görünür bağlantı gerçek servis kapsamıyla gösterilmeli.');
    ensure(array_column(Omnigo\InboxQuestionFilters::directSources($db,2,$store),'key')===['ciceksepeti'],
        'Pazaryeri sorusu seçimi mağazaya ait bağlantılarla sınırlı olmalı.');
    $health=new DirectMarketplaceHealth($db,$store);
    $writeHealth=array_column($health->cards(1,'Test A',true,['ciceksepeti'=>'ready']),'updatesEnabled','provider');
    ensure($writeHealth===['amazontr'=>true,'ciceksepeti'=>true,'mediamarkt'=>true],
        'Doğrudan bağlantılı pazaryerleri mağaza gönderim izniyle stok ve fiyat bölümünde etkin olmalı.');
    ensure(!in_array(true,array_column($health->cards(1,'Test A'),'updatesEnabled'),true),
        'Mağaza gönderim izni kapalıyken pazaryeri gönderimi etkin görünmemeli.');
    $prepareComparison=static function(string $provider)use($db):void{
        $key=DirectMarketplaceSyncAdapter::stateKey(1,$provider,'reconciliation');
        $state=['connectionVersion'=>2,'from'=>strtotime('2026-11-28T00:00:00Z'),'through'=>strtotime('2026-12-05T00:00:00Z')];
        $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
            [$key,json_encode($state,JSON_THROW_ON_ERROR),time()]);
    };
    $prepareComparison('ciceksepeti');
    $run('ciceksepeti','reconciliation');
    ensure($transfer->status(1,'ciceksepeti')['reconciliation']['comparison']===null,'İlk sayfa mutabakat sonucu olarak yayımlanmamalı.');
    $run('ciceksepeti','reconciliation');
    $flowerComparison=$transfer->status(1,'ciceksepeti')['reconciliation']['comparison'];
    ensure($flowerComparison['state']==='healthy'&&$flowerComparison['orderCount']===1&&$flowerComparison['matchedCount']===1
        &&$flowerComparison['amountChecked']===0,'Çiçeksepeti çok sayfalı alt satırları eşleşmeli ve tutar doğrulanmış sayılmamalı.');

    $prepareComparison('mediamarkt');
    $validMedia=$db->one("SELECT payload FROM recent_orders WHERE company_id=1 AND provider='mediamarkt'")['payload'];
    $different=json_decode($validMedia,true,64,JSON_THROW_ON_ERROR);
    $different['grossCents']++;
    $different['products'][0]['quantity']++;
    $db->run("UPDATE recent_orders SET payload=? WHERE company_id=1 AND provider='mediamarkt'",[json_encode($different,JSON_THROW_ON_ERROR)]);
    $run('mediamarkt','reconciliation');
    $mediaComparison=$transfer->status(1,'mediamarkt')['reconciliation']['comparison'];
    ensure($mediaComparison['state']==='issue'&&$mediaComparison['counts']['amount']===1
        &&$mediaComparison['counts']['lines']===1&&$mediaComparison['matchedCount']===0,'Gerçek farklar aktarım başarısından bağımsız raporlanmalı.');
    ensure($db->one("SELECT payload FROM recent_orders WHERE company_id=1 AND provider='mediamarkt'")['payload']!==$validMedia,
        'Mutabakat siparişi değiştirmemeli.');
    $db->run("UPDATE recent_orders SET payload=? WHERE company_id=1 AND provider='mediamarkt'",[$validMedia]);
    $emptyScope=Omnigo\DirectOrderReconciliation::compare($db,2,'mediamarkt',[],strtotime('2026-11-28'),strtotime('2026-12-05'));
    ensure($emptyScope['state']==='empty'&&$emptyScope['orderCount']===0,'Başka mağazanın veya boş bir dönemin kayıtları eşleşmiş sayılmamalı.');
    $cards=array_column($health->cards(1,'Test A'),null,'channel');
    ensure($cards['Çiçeksepeti']['status']==='ready'&&$cards['Çiçeksepeti']['services']['catalog']['status']==='ready','Kart gerçek sipariş ve stok durumunu göstermeli.');
    ensure($cards['Çiçeksepeti']['reconciliation']['state']==='healthy'&&$cards['MediaMarkt Türkiye']['reconciliation']['state']==='issue',
        'Bağlantı kontrolü ayrı mutabakat sonucunu göstermeli.');
    ensure($cards['Çiçeksepeti']['services']['questions']['status']==='ready','Sorular ancak her iki okuma tamamlandığında sağlıklı görünmeli.');
    ensure($cards['Amazon Türkiye']['services']['questions']['status']==='seller_panel','Amazon gelen mesajlar için Satıcı Merkezi kapsamı göstermeli.');
    ensure($cards['Amazon Türkiye']['services']['requests']['status']!=='ready','Amazon iptal okuması iade aktarımını doğrulamamalı.');
    ensure($cards['MediaMarkt Türkiye']['services']['payouts']['status']==='waiting','API sonucu olmadan hakediş teyidi gösterilmemeli.');
    $settings->changeVisibilityOrConnection(1,'ciceksepeti',['action'=>'hide','version'=>2],$actor);
    ensure(!in_array('Çiçeksepeti',array_column($health->cards(1,'Test A'),'channel'),true),'Gizlenen bağlantı kartı görünmemeli.');
    ensure(!in_array('ciceksepeti',array_column(Omnigo\InboxQuestionFilters::directSources($db,1,$store),'key'),true),
        'Gizlenen bağlantı soru seçiminde yer almamalı.');
    ensure($transfer->status(1,'ciceksepeti')['orders']['lastSuccessAt']!==null,'Kartı gizlemek aktarımı durdurmamalı.');
    ensure(count($health->transfers(2))===1,'Aktarım özeti yalnız seçili mağazayı göstermeli.');
    $productFile=(new Omnigo\FileCenterProducts($db,$store))->listing(1,0,'MM-SKU');
    ensure(in_array('MediaMarkt Türkiye',array_column($productFile['providers'],'name'),true),'Dosya Merkezi Stok Kartları üzerindeki MediaMarkt kataloğunu göstermeli.');
    ensure(!in_array('Çiçeksepeti',array_column($productFile['providers'],'name'),true),'Gizlenen kataloğun sütunu gösterilmemeli.');
    $emptyOffers=Omnigo\DirectMarketplacePages::catalog('mediamarkt',['offers'=>[],'total_count'=>0],0);
    ensure($emptyOffers['expectedOfferCount']===0,'An explicitly empty Mirakl seller feed can confirm absence.');
    $amazonStateKey=DirectMarketplaceSyncAdapter::stateKey(1,'amazontr','stock');
    $amazonState=$db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$amazonStateKey])['preference_value'];
    $proof=json_decode($amazonState,true,32,JSON_THROW_ON_ERROR);
    ensure($proof['catalogFullCoverage']===true,'Amazon absence needs the complete seller offer count.');
    ensure($proof['catalogLastVerifiedStart']===$proof['catalogPassStartedAt'],'Complete catalogue preserves the last fully verified start.');
    $proof['catalogPassStartedAt']=time()-2400;
    $amazonObserved=$db->one("SELECT observed_at FROM inventory_listings WHERE company_id=1 AND provider='Amazon Türkiye' AND sku='A-SKU'")['observed_at'];
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',
        [json_encode($proof,JSON_THROW_ON_ERROR),$amazonStateKey]);
    $db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Amazon Türkiye' AND sku='A-SKU'",[gmdate('c',time()-2200)]);
    $amazonFile=(new Omnigo\FileCenterProducts($db,$store))->listing(1,0,'A-SKU');
    ensure($amazonFile['items'][0]['markets']['Amazon Türkiye']['listed']===true,
        'A verified Amazon scan can contain observations earlier than the regular thirty-minute cutoff.');
    $noAmazonOffer=(new Omnigo\FileCenterProducts($db,$store))->listing(1,0,'MM-SKU')['items'][0]['markets']['Amazon Türkiye'];
    ensure(!$noAmazonOffer['listed']&&$noAmazonOffer['status']==='not_found','Complete seller scope can confirm a missing listing.');
    $marketplaceState=static fn()=>array_column((new Omnigo\InventoryRead($db))->productDetail(1,$productFile['items'][0]['key'])['items'][0]['marketplaceAvailability'],'status','provider')['Amazon Türkiye'];
    ensure($marketplaceState()==='not_found','Stock card sales details use the complete seller scope.');
    $proof['catalogFullCoverage']=false;
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',
        [json_encode($proof,JSON_THROW_ON_ERROR),$amazonStateKey]);
    $unknownAmazonOffer=(new Omnigo\FileCenterProducts($db,$store))->listing(1,0,'MM-SKU')['items'][0]['markets']['Amazon Türkiye'];
    ensure(!$unknownAmazonOffer['listed']&&$unknownAmazonOffer['status']!=='not_found','A restricted seller scan cannot establish absence.');
    ensure($marketplaceState()==='unknown','Stock card sales details cannot establish absence from a partial Amazon scan.');
    $oldProof=Omnigo\InventoryMarketplaceFilter::verifiedPassStart($db,1,'amazontr');
    ensure($oldProof===$proof['catalogLastVerifiedStart'],'A partial run cannot bring back offers missing from the previous verified pass.');
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[$amazonState,$amazonStateKey]);
    $db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=1 AND provider='Amazon Türkiye' AND sku='A-SKU'",[$amazonObserved]);
    $orders=(new OrderList($db))->listing($actor,1,['from'=>'2026-11-01','to'=>'2026-11-30','provider'=>'mediamarkt']);
    ensure($orders['total']===1&&$orders['items'][0]['externalId']==='M-1','MediaMarkt sipariş ekranında filtrelenebilmeli.');
    $stock=(new InventoryRead($db))->listing(1,filter:'stocked',provider:'MediaMarkt Türkiye');
    ensure($stock['total']===1&&in_array('MediaMarkt Türkiye',$stock['providers'],true),'MediaMarkt güncel stok görünümünde filtrelenebilmeli.');
    $mediaOfferActive=false;
    $mediaDraftActive=true;
    $run('mediamarkt','stock');
    ensure($mediaProof()['count']===1&&$mediaProof()['total']===2,'The complete seller scan must cover its one priced, in-stock offer.');
    $savedOffer=$inventory->listing(1,'MM-SKU',filter:'all')['items'][0]['marketplaceStocks'][0];
    ensure($savedOffer['saleActive']===false&&$savedOffer['quantity']===0,'Daha önce açılan teklif kapanınca mevcut kart güncellenmeli.');
    $activated=$inventory->listing(1,'MM-DRAFT',filter:'stocked',provider:'MediaMarkt Türkiye')['items'];
    ensure(count($activated)===1&&$activated[0]['marketplaceQuantity']===3,'Satışa açılan teklif bir sonraki başarılı taramada otomatik gelmeli.');
    Omnigo\MarketplaceStockSchema::install($db);
    Omnigo\MarketplaceStockSchema::installAccess($db);
    $db->run('INSERT INTO marketplace_model_access(company_id,enabled) VALUES(1,1)');
    $flowerKey=$inventory->listing(1,'CS-1',filter:'all')['items'][0]['key'];
    $listings=new Omnigo\ActiveMarketplaceListings($db);
    $amazonMfn=$inventory->listing(1,'A-SKU',filter:'all')['items'][0]['key'];
    $amazonFba=$inventory->listing(1,'A-FBA',filter:'all')['items'][0]['key'];
    $amazonTargets=$listings->writableProductTargets(1,$amazonMfn);
    ensure(count($amazonTargets)===1&&$amazonTargets[0]['provider']==='Amazon Türkiye','Amazon satıcı stoğu karttan gönderilebilmeli.');
    ensure($listings->writableProductTargets(1,$amazonFba)===[],'Amazon depo stoğu gönderim hedefi olmamalı.');
    $mediaTargets=$listings->writableProductTargets(1,$activated[0]['key']);
    ensure(count($mediaTargets)===1&&$mediaTargets[0]['provider']==='MediaMarkt Türkiye'&&$mediaTargets[0]['remoteId']==='100',
        'MediaMarkt stok kartı yalnız doğrulanmış ve satışa açık teklife göndermeli.');
    ensure($listings->writableProductTargets(1,$inventory->listing(1,'MM-SKU',filter:'all')['items'][0]['key'])===[],
        'MediaMarkt satışa kapatılan teklif gönderim hedefi olmamalı.');
    ensure($listings->writableProductTargets(1,$flowerKey)===[],'Satışa kapalı Çiçeksepeti kartı gönderim hedefi olamaz.');
    $flowersStatus='YAYINDA';
    $run('ciceksepeti','stock');
    $targets=$listings->writableProductTargets(1,$flowerKey);
    ensure(count($targets)===1&&$targets[0]['provider']==='Çiçeksepeti','Satışa açılan ve doğrulanan ilan karttan gönderilebilmeli.');
    $queue=new Omnigo\MarketplaceStockQueue($db,new Omnigo\MarketplaceStockPolicy($db),Omnigo\MarketplaceStockPilot::load());
    $queued=$queue->submit(1,['requestId'=>'test-flowers-quantity-01','productKey'=>$flowerKey,'listingKey'=>$targets[0]['key'],
        'provider'=>'Çiçeksepeti','sourceQuantity'=>0,'quantity'=>3,'confirmed'=>true],$actor);
    $price=(new Omnigo\MarketplacePriceQueue($db))->add(1,['requestId'=>'test-flowers-price-01','productKey'=>$flowerKey,
        'priceCents'=>19900,'confirmed'=>true],$actor);
    ensure($queued['state']==='queued'&&$price[0]['state']==='queued'&&$price[0]['provider']==='ciceksepeti',
        'Mevcut Stok Kartı stok ve fiyat kuyruklarını seçili Çiçeksepeti bağlantısına yönlendirmeli.');
    $outbound=$db->one('SELECT connection_version FROM marketplace_stock_requests WHERE company_id=1');
    ensure((int)$outbound['connection_version']===$store->version(1,'ciceksepeti'),'Gönderim aktif doğrudan bağlantı sürümüne bağlı olmalı.');
    ensure(!$db->all('SELECT id FROM recent_orders WHERE company_id=2'),'Siparişler başka mağazaya taşınmamalı.');
    $settings->changeVisibilityOrConnection(1,'mediamarkt',['action'=>'disconnect','version'=>2],$actor);
    ensure($transfer->status(1,'mediamarkt')['stock']['state']==='idle','Bağlantı kalkınca yalnız o pazaryerinin kuyruğu durmalı.');
    ensure(count($db->all('SELECT id FROM recent_orders WHERE company_id=1'))===3,'Bağlantı kalkınca önceki siparişler korunmalı.');
    $readShop=new class implements \Omnigo\ReadOnlyAdapter{
        public array $companies=[];
        public function syncReadOnly(int $companyId,int $deadline):void{$this->companies[]=$companyId;}
    };
    $scopedQueue=new \Omnigo\SyncQueue($db,['n11'=>$readShop]);
    foreach([1,2] as $id)$scopedQueue->enqueue($id,'n11');
    $db->run("UPDATE jobs SET next_run=0,state='pending' WHERE provider='n11'");
    ensure($scopedQueue->runOne(time(),['n11'],time()+5,company:2)&&$readShop->companies===[2],
        'A stock reading slot reserved for one company does not pick another tenant even when its job is older.');
    ensure((int)$db->one("SELECT next_run FROM jobs WHERE company_id=1 AND provider='n11'")['next_run']===0,
        'A scoped worker leaves the other tenant queue untouched.');
    foreach([31=>['orders','inventory'],32=>['orders'],33=>['orders','inventory'],34=>['inventory'],35=>['orders','inventory']] as $id=>$live){
        $db->run('INSERT INTO companies(id,name) VALUES(?,?)',[$id,'New store '.$id]);
        $profile=['setupOptions'=>['live'=>$live,'manual'=>[]],'workspacePolicy'=>['inventory'=>['mode'=>$id===35?'store':'marketplace']]];
        $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,json_encode($profile)]);
        if($id===33)$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(?,'channels',?,?)",
            [$id,json_encode(['name'=>'n11','status'=>'active','storeName'=>'Mixed','connection'=>'not_connected']),gmdate('c')]);
        $settings->saveStore($id,'mediamarkt',['action'=>'add','storeName'=>'Direct '.$id,'version'=>0],$actor);
        $saved=$settings->saveAndSchedule($id,'mediamarkt',$config['mediamarkt']+['version'=>1],$actor);
        ensure($saved['transfer']['orders']['state']===($id===34?'idle':'pending'),'Only selected order reads can start independently.');
        ensure($saved['transfer']['stock']['state']==='idle','No catalog without a verified read.');
        if($id===34)continue;
        $adapter=new DirectMarketplaceSyncAdapter($db,$store,'mediamarkt','orders',$reader);
        $adapter->syncReadOnly($id,time()+30);
        ensure($transfer->status($id,'mediamarkt')['stock']['state']===($id===31?'pending':'idle'),'Respect explicit scope and mixed-store activation.');
        ensure((bool)$db->one('SELECT company_id FROM inventory_tracking WHERE company_id=?',[$id])===($id===31),'Never enable manual or unselected catalog.');
        if($id===33){
            $db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(?,?)',[$id,gmdate('c')]);
            $adapter->syncReadOnly($id,time()+30);
            ensure($transfer->status($id,'mediamarkt')['stock']['state']==='pending','Resume after standard catalog activation.');
        }
    }
    echo "Üç pazaryerinde sipariş, stok, sayfalama, test ortamı ve mağaza ayrımı geçti.\n";
}finally{unlink($key);}

// Simulate simultaneous due jobs in two stores without using marketplace credentials.
$queueDb=new Database(['dsn'=>'sqlite::memory:']);
$queueDb->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($queueDb);
RecentOrderSchema::install($queueDb);
ProviderRequestGate::install($queueDb);
$queueDb->run("INSERT INTO companies VALUES(1,'A'),(2,'B')");
$queueDb->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(1,?)',[gmdate('c')]);
$log=new ArrayObject();
$readers=[];
foreach(DirectMarketplaceTransfers::jobNames() as $jobName){
    $readers[$jobName]=new class($jobName,$log) implements Omnigo\ReadOnlyAdapter {
        public function __construct(private string $name,private ArrayObject $log){}
        public function syncReadOnly(int $companyId,int $deadline):void{
            $this->log[]=[$this->name,$companyId,$deadline];
        }
    };
}
$direct=new SyncQueue($queueDb,$readers);
$returns=DirectMarketplaceTransfers::serviceJobs('mediamarkt')['requests'];
$orders=DirectMarketplaceTransfers::jobs('teknosa')['orders'];
$finance=DirectMarketplaceTransfers::serviceJobs('shopify')['finance'];
$stock=DirectMarketplaceTransfers::jobs('ciceksepeti')['stock'];
$amazon=DirectMarketplaceTransfers::serviceJobs('amazontr')['amazonReturns'];
$now=time();
foreach([[$orders,1],[$finance,1],[$returns,2],[$stock,1],[$amazon,1],[$returns,1]] as $pos=>[$jobName,$tenant]){
    $queueDb->run("INSERT INTO jobs(company_id,provider,state,next_run) VALUES(?,?,'pending',?)",[$tenant,$jobName,$now-100+$pos]);
}
$queueDb->run("INSERT INTO provider_request_gates(company_id,provider,retry_until) VALUES(1,'mediamarkt',?)",[$now+300]);
DirectMarketplaceTransfers::runDue($direct,$now+4,1);
ensure(count($log)===0,'An exhausted deadline must not claim jobs');
$deadline=$now+14;
DirectMarketplaceTransfers::runDue($direct,$deadline,1);
ensure($log->getArrayCopy()===[[$orders,1,$deadline],[$returns,2,$deadline],[$amazon,1,$deadline],[$stock,1,$deadline],[$finance,1,$deadline]],
    'Oldest job, cross-store returns, reserved jobs and remaining work should all advance');
$held=$queueDb->one('SELECT next_run,attempts FROM jobs WHERE company_id=1 AND provider=?',[$returns]);
ensure((int)$held['next_run']>=$now+300&&(int)$held['attempts']===0,'The provider cooldown must be respected');
DirectMarketplaceTransfers::runDue($direct,$deadline,null);
ensure(count($log)===5,'Completed and deferred jobs must not run twice');

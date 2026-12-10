<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,DirectMarketplaceConnections,DirectMarketplaceProbe,DirectMarketplaceStore,HttpError,IntegrationVault,InventorySchema,MarketplaceGate,RecentOrderSchema};

function check(bool $valid,string $message): void
{
    if(!$valid)throw new RuntimeException($message);
}

function rejects(callable $work,int $status): void
{
    try{$work();}catch(HttpError $error){
        check($error->getCode()===$status,'Beklenen hata kodu alınmadı.');
        return;
    }
    throw new RuntimeException('Geçersiz işlem kabul edildi.');
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'Test A'),(2,'Test B')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$admin=['id'=>1,'role'=>'admin'];
$key=tempnam(sys_get_temp_dir(),'omnigo-direct-');
file_put_contents($key,random_bytes(32));
try{
    $vault=new IntegrationVault($db,$key);
    $storage=new DirectMarketplaceStore($db,$key);
    $connections=new DirectMarketplaceConnections($db,$storage);
    $samples=[
        'amazontr'=>['clientId'=>'example-client','clientSecret'=>'example-secret','refreshToken'=>'example-refresh','sellerId'=>'AMAZON123'],
        'ciceksepeti'=>['sellerId'=>'231','apiKey'=>'example-flowers','environment'=>'sandbox'],
        'mediamarkt'=>['apiHost'=>'https://mediamarkt-tr.mirakl.net/login','shopId'=>'42','apiKey'=>'example-media'],
    ];
    check(count($connections->listing(1))===3,'Üç yeni pazaryeri listelenmeli.');
    foreach($samples as $provider=>$fields){
        $path='/api/management/marketplaces/'.$provider;
        check(MarketplaceGate::protects($path)&&MarketplaceGate::protects($path,'POST'),'Yönetici kilidi iki yöntemi de korumalı.');
        rejects(fn()=>$connections->save(1,$provider,$fields+['version'=>0],['id'=>1,'role'=>'client']),403);
        $saved=$connections->save(1,$provider,$fields+['version'=>0],$admin);
        check($saved['configured']&&$saved['version']===1,'İlk kayıt tamamlanmalı.');
        $expectedStatus=['selected'=>true,'configured'=>true,'storeName'=>'','version'=>1,'hidden'=>false];
        if($provider==='amazontr')$expectedStatus['storedFieldNames']=array_keys($fields);
        check($connections->status(1,$provider)===$expectedStatus,'Durum gizli bilgileri döndürmemeli.');
        check(!$connections->status(2,$provider)['configured'],'Diğer mağazaya bağlantı taşınmamalı.');
        check($storage->read(1,$provider)['fields']===DirectMarketplaceConnections::validate($provider,$fields),'Şifreli kayıt okunabilmeli.');
        rejects(fn()=>$connections->save(1,$provider,$fields+['version'=>0],$admin),409);
        check($connections->status(1,$provider)['version']===1,'Eski sürüm kaydı değiştirmemeli.');
    }
    check(!$db->all('SELECT * FROM jobs'),'Kayıt otomatik aktarım başlatmamalı.');
    check(!$db->all('SELECT payload FROM records'),'Yeni kayıtlar eski pazaryeri şemasına yazılmamalı.');
    check(!str_contains(json_encode($db->all('SELECT preference_value FROM application_preferences')),'example-'),'Açık API bilgisi saklanmamalı.');
    check(count($db->all('SELECT * FROM audit'))===3,'Başarılı kayıtlar işlem geçmişinde görünmeli.');
    $store=$connections->saveStore(2,'amazontr',['action'=>'add','storeName'=>'Amazon Test','version'=>0],$admin);
    check($store['selected']&&!$store['configured'],'Mağaza tanımı, API bağlantısı olarak gösterilmemeli.');
    rejects(fn()=>$connections->verify(2,'amazontr'),409);
    rejects(fn()=>$connections->saveStore(2,'amazontr',['action'=>'add','storeName'=>'Tekrar','version'=>1],$admin),409);
    rejects(fn()=>$connections->saveAndSchedule(2,'amazontr',['refreshToken'=>'first-token','version'=>1],$admin),400);
    $saved=$connections->save(2,'amazontr',$samples['amazontr']+['version'=>1],$admin);
    check($saved['configured']&&$saved['storeName']==='Amazon Test','API kaydı mağaza adını korumalı.');
    $edited=$connections->saveStore(2,'amazontr',['action'=>'edit','storeName'=>'Yeni ad','version'=>2],$admin);
    check($edited['configured']&&$storage->read(2,'amazontr')['fields']['clientSecret']===$samples['amazontr']['clientSecret'],'Mağaza adı değişirken API bilgileri korunmalı.');
    rejects(fn()=>$connections->saveAndSchedule(2,'amazontr',['refreshToken'=>'stale-token','version'=>2],$admin),409);
    rejects(fn()=>$connections->saveAndSchedule(2,'amazontr',['version'=>3],$admin),400);
    $rotated=$connections->saveAndSchedule(2,'amazontr',[
        'clientId'=>'','clientSecret'=>'','sellerId'=>'','refreshToken'=>'rotated-token','version'=>3,
    ],$admin);
    check($rotated['version']===4&&!str_contains(json_encode($rotated),'rotated-token'),'Yenileme belirteci güncellenmeli ve yanıt içinde görünmemeli.');
    check($storage->read(2,'amazontr')['fields']===array_replace(['storeName'=>'Yeni ad']+$samples['amazontr'],['refreshToken'=>'rotated-token']),
        'Yalnızca yenileme belirteci değişmeli.');
    $vault->save(2,$samples['ciceksepeti'],'ciceksepeti');
    check($connections->status(2,'ciceksepeti')['configured'],'Eski şifreli bağlantı okunabilmeli.');
    $legacyEdited=$connections->saveStore(2,'ciceksepeti',['action'=>'edit','storeName'=>'Fiesta Test','version'=>1],$admin);
    check($legacyEdited['version']===2&&$storage->read(2,'ciceksepeti')['fields']['apiKey']===$samples['ciceksepeti']['apiKey'],'Eski şifreli bağlantı korunmalı.');
    rejects(fn()=>$connections->saveStore(2,'ciceksepeti',['action'=>'edit','storeName'=>'Eski sürüm','version'=>1],$admin),409);
    check($connections->status(2,'ciceksepeti')['storeName']==='Fiesta Test','Yinelenen kayıt geçerli adı değiştirmemeli.');
    $policy=fn(string $action,int $version)=>$connections->changeVisibilityOrConnection(2,'ciceksepeti',compact('action','version'),$admin);
    rejects(fn()=>$connections->changeVisibilityOrConnection(2,'ciceksepeti',['action'=>'hide','version'=>2],['id'=>1,'role'=>'client']),403);
    check($policy('hide',2)['hidden']&&$connections->status(2,'ciceksepeti')['configured'],'Kartı gizlemek bağlantıyı kaldırmamalı.');
    check(!$policy('show',3)['hidden'],'Kart yeniden gösterilebilmeli.');
    rejects(fn()=>$policy('delete',3),409);
    $disconnected=$policy('disconnect',4);
    check($disconnected['selected']&&!$disconnected['configured']&&$disconnected['storeName']==='Fiesta Test','Bağlantı kaldırılırken mağaza korunmalı.');
    check($vault->get(2,'ciceksepeti')===null&&$connections->status(1,'ciceksepeti')['configured'],'Yalnız seçilen mağazanın eski anahtarı temizlenmeli.');
    check(!$policy('delete',5)['selected']&&!$connections->status(2,'ciceksepeti')['selected'],'Kaldırılan mağaza kendiliğinden görünmemeli.');
    $readded=$connections->saveStore(2,'ciceksepeti',['action'=>'add','storeName'=>'Yeni kayıt','version'=>6],$admin);
    check($readded['version']===7&&$readded['selected']&&!$readded['configured'],'Mağaza yeniden eklenirken eski bağlantı dönmemeli.');
    rejects(fn()=>DirectMarketplaceConnections::validate('mediamarkt',array_replace($samples['mediamarkt'],['apiHost'=>'https://mediamarkt.mirakl.net@localhost'])),400);
    $media=DirectMarketplaceConnections::validate('mediamarkt',array_replace($samples['mediamarkt'],['apiHost'=>'https://mediamarktsaturn.mirakl.net/login']));
    check($media['apiHost']==='https://mediamarktsaturn.mirakl.net','MediaMarkt satıcı adresi ana adrese dönüştürülmeli.');
    rejects(fn()=>DirectMarketplaceConnections::validate('ciceksepeti',array_replace($samples['ciceksepeti'],['environment'=>'other'])),400);
    $requests=[];
    $transport=new DirectMarketplaceProbe(function(string $url,array $headers,?array $form)use(&$requests): array{
        $requests[]=[$url,$headers,$form];
        return match(count($requests)){
            1=>['access_token'=>'example-access'],
            2=>['payload'=>[['marketplace'=>['id'=>'A33AVAJ2PDY3EV'],'participation'=>['isParticipating'=>true]]]],
            3,4=>['categories'=>[]],
            5=>['offers'=>[]],
        };
    });
    $transport->verify('amazontr',$samples['amazontr']);
    $transport->verify('ciceksepeti',$samples['ciceksepeti']);
    $transport->verify('ciceksepeti',array_replace($samples['ciceksepeti'],['environment'=>'production']));
    $transport->verify('mediamarkt',$samples['mediamarkt']);
    check($requests[0][2]['refresh_token']==='example-refresh'&&in_array('x-amz-access-token: example-access',$requests[1][1],true),'Amazon LWA akışı hatalı.');
    check($requests[2][0]==='https://sandbox-apis.ciceksepeti.com/api/v1/Categories'&&in_array('User-Agent: 231',$requests[2][1],true),'Çiçeksepeti test adresi veya satıcı alanı hatalı.');
    check($requests[3][0]==='https://apis.ciceksepeti.com/api/v1/Categories','Çiçeksepeti canlı adresi hatalı.');
    check($requests[4][0]==='https://mediamarkt-tr.mirakl.net/api/offers?shop_id=42&max=1'&&$requests[4][2]===null,'MediaMarkt kontrolü yalnız seçili mağazanın tekliflerini okumalı.');
    rejects(fn()=>(new DirectMarketplaceProbe(static fn()=>[]))->verify('amazontr',$samples['amazontr']),422);
    rejects(fn()=>$connections->verify(2,'mediamarkt'),409);
    $db->run("INSERT INTO companies VALUES(3,'FIESTA ANKASTRE')");
    $health=new \Omnigo\DirectMarketplaceHealth($db,$storage);
    $fiestaCard=static fn()=>array_values(array_filter($health->cards(3,'FIESTA ANKASTRE'),static fn($row)=>$row['provider']==='teknosa'));
    check($fiestaCard()[0]['status']==='not_configured','Fiesta must see the setup card before registration.');
    check(!in_array('teknosa',array_column($connections->listing(2),'provider'),true),'Store isolation failed.');
    rejects(fn()=>$connections->status(2,'teknosa'),404);
    $connections->saveStore(3,'teknosa',['action'=>'add','storeName'=>'Fiesta','version'=>0],$admin);
    $sample=['shopId'=>'123','apiKey'=>'fixture-only'];
    $saved=$connections->saveAndSchedule(3,'teknosa',$sample+['version'=>1],$admin);
    check($saved['configured']&&!isset($saved['apiKey'])&&isset($saved['transfer']['orders'],$saved['transfer']['stock']),'Teknosa credentials must schedule order and catalog reads.');
    (new DirectMarketplaceProbe(static function($url,$headers){
        check($url==='https://teknosatr-prod.mirakl.net/api/offers?shop_id=123&max=1'&&in_array('Authorization: fixture-only',$headers,true),'Unexpected probe.');
        return ['offers'=>[]];
    }))->verify('teknosa',$sample);
    echo "Yeni pazaryeri bağlantıları, mağaza ayrımı, yetki kontrolü ve API doğrulama istekleri geçti.\n";
}finally{unlink($key);}

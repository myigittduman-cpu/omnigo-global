<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{BackupFiles,Database,InventorySupplierFeed,InventorySupplierFeedSource,InventorySupplierFeedTestWorker,InventorySchema};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function reject(callable $operation):void{
    try{$operation();}catch(DomainException|InvalidArgumentException|OutOfBoundsException){return;}
    throw new RuntimeException('Geçersiz test isteği kabul edildi.');
}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'XML Deneme'),(2,'Ayrı Deneme')");
$key=str_repeat('b',64);
foreach([[1,'A-1','Deneme ürünü',9],[2,'B-1','Diğer mağaza ürünü',17]] as [$company,$sku,$title,$stock])
    $db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,quantity,updated) VALUES(?,?,?,?,'123','',?,?)",[$company,$key,$title,$sku,$stock,gmdate('c')]);
$folder=sys_get_temp_dir().'/omnigo-supplier-worker-'.bin2hex(random_bytes(8));mkdir($folder,0700);
try{
    $mapping=['record'=>'Item','sku'=>'SKU','barcode'=>'Barcode','quantity'=>'Stock','price'=>'Price'];
    $profile=['enabled'=>true,'mode'=>'test','company'=>1,'id'=>'sample','interval'=>300,'file'=>'feed.xml','mapping'=>$mapping];
    $data=static fn($stock)=>'<Feed xmlns:x="urn:sample"><x:Item><x:SKU>A-1</x:SKU><x:Barcode>123</x:Barcode><x:Stock>'.$stock.'</x:Stock><x:Price>99,90</x:Price></x:Item><x:Item><x:SKU>B-1</x:SKU></x:Item><x:Item><x:SKU>TEKRAR</x:SKU></x:Item><x:Item><x:SKU>tekrar</x:SKU></x:Item><x:Item><x:SKU>HATA</x:SKU><x:Stock>-1</x:Stock></x:Item></Feed>';
    file_put_contents($folder.'/feed.xml',$data(0));
    $source=new InventorySupplierFeedSource($folder);$now=1000;$calls=0;
    $worker=new InventorySupplierFeedTestWorker($db,$folder.'/status',function($profile)use($source,&$calls){$calls++;return $source->read($profile);},function()use(&$now){return $now;});
    $status=static fn()=>json_decode(file_get_contents($folder.'/status/1-sample.json'),true,20,JSON_THROW_ON_ERROR);
    check($worker->run($profile)==='updated','İlk test aktarımı çalışmalı.');
    $preview=$status()['lastSuccess']['preview'];
    check(array_column($preview,'state')===['matched','card_missing','duplicate_sku','duplicate_sku','invalid_fields'],'XML kart eşlemesi ve hata durumları yanlış.');
    check($preview[0]['quantity']===0&&$preview[0]['priceCents']===9990&&$preview[1]['quantity']===null,'Eksik stokla sıfır ve kuruş ayrımı korunmalı.');
    check($worker->run($profile)==='waiting'&&$calls===1,'Periyot dolmadan kaynak tekrar okunmamalı.');
    $now+=300;check($worker->run($profile)==='unchanged','Aynı XML tekrar yeni veri sayılmamalı.');
    file_put_contents($folder.'/feed.xml',$data(4));$now+=300;
    check($worker->run($profile)==='updated'&&$status()['lastSuccess']['preview'][0]['quantity']===4,'Güncel dosya sonraki turda okunmalı.');
    $saved=$status()['lastSuccess'];
    file_put_contents($folder.'/feed.xml','<!DOCTYPE Feed><Feed/>');$now+=300;
    check($worker->run($profile)==='failed'&&$status()['lastSuccess']===$saved&&$status()['nextRun']===$now+60,'Hatalı dosyada son doğrulanan sonuç korunmalı.');
    $now+=60;check($worker->run($profile)==='failed'&&$status()['nextRun']===$now+120,'Tekrar deneme aralığı artmalı.');
    file_put_contents($folder.'/feed.xml',$data(6));$now+=120;
    check($worker->run($profile)==='updated'&&$status()['failures']===0,'Kaynak düzelince otomatik aktarım toparlanmalı.');
    reject(fn()=>$worker->run([...$profile,'mode'=>'live']));
    reject(fn()=>$source->read(['file'=>'../feed.xml']));
    reject(fn()=>$source->read(['url'=>'https://127.0.0.1/feed.xml','host'=>'127.0.0.1']));
    reject(fn()=>InventorySupplierFeed::parse($data(4),[...$mapping,'sku'=>'missing']));
    check(array_map('intval',array_column($db->all('SELECT quantity FROM inventory_products ORDER BY company_id'),'quantity'))===[9,17],'XML test işi mağaza stoğunu değiştirmemeli.');
    check((int)$db->one('SELECT COUNT(*) n FROM records')['n']===0,'XML test işi pazaryeri veya bağlantı kayıtlarına yazmamalı.');
    echo "XML otomatik test aktarımı: periyot, alan eşleme, sıfır, tekrar, firma ayrımı, güvenli kaynak ve toparlanma doğrulandı.\n";
}finally{BackupFiles::removeStaging($folder);}

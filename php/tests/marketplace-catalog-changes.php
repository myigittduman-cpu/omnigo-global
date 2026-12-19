<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCatalog,InventorySchema,MarketplaceCatalogChanges};
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(5,'Other')");
$catalog=new InventoryCatalog($db);
$events=new MarketplaceCatalogChanges($db);
$item=['id'=>'1','title'=>'Washer','sku'=>'AA','barcode'=>'','quantity'=>2,'offerPriceCents'=>35000];
$channel='PTT AVM';
$catalog->observe(4,$channel,$item);
$db->transaction(function()use($catalog,$item,$channel){
    foreach ([['sku'=>'BB'],['sku'=>'BB'],['id'=>'2','sku'=>'CC']] as $patch)
        $catalog->observe(4,$channel,[...$item,...$patch]);
});
$feed=$events->feed(4,$channel);
if(count($feed['open'])!==1 || count($feed['recent'])!==3 || $feed['open'][0]['changes']['sku']!==['before'=>'AA','after'=>'BB'])
    throw new RuntimeException('Review or replay failed');
if($db->one("SELECT sku FROM inventory_listings WHERE remote_id='1'")['sku']!=='AA')throw new RuntimeException('Identity overwritten');
foreach ([8,8] as $qty)$catalog->observe(4,$channel,[...$item,'quantity'=>$qty]);
$feed=$events->feed(4,$channel);
if($feed['open']||count($feed['recent'])!==4||$feed['recent'][0]['changes']['quantity']!==['before'=>2,'after'=>8])throw new RuntimeException('Recovery or deduplication failed');
if($events->feed(5,$channel)['recent']||$events->feed(4,'n11')['recent'])throw new RuntimeException('Scope mismatch');
$normalize=static fn(array $data):array=>Omnigo\InventoryCatalogPage::normalize('pttavm',[[...[
    'urunId'=>'1','urunAdi'=>'Yeni Ürün','urunKodu'=>'AA','miktar'=>8],...$data]],0)['items'][0];
$photo='https://example.com/image-new.jpg';
$catalog->observe(4,$channel,$normalize(['urunAciklamasi'=>'<p>Net ölçüler</p><script>unsafe()</script>','images'=>[$photo],
    'categoryName'=>'Beyaz eşya','attributes'=>[['name'=>'Renk','value'=>'Beyaz']]]));
$catalog->observe(4,$channel,$normalize([]));
$key=$db->one("SELECT product_key FROM inventory_listings WHERE remote_id='1'")['product_key'];
$stocks=new Omnigo\InventorySourceStock($db);
$content=$stocks->forKeys(4,[$key],includeContent:true)[$key][0]['content'];
if($content['description']!=='Net ölçüler'||$content['images']!==[$photo]||$content['attributes']!==['Renk'=>'Beyaz']
    ||$content['category']!=='Beyaz eşya'||$content['title']!=='Yeni Ürün')throw new RuntimeException('Omitted product details were lost.');
if($db->one('SELECT title FROM inventory_products WHERE company_id=4 AND product_key=?',[$key])['title']!=='Yeni Ürün')
    throw new RuntimeException('Marketplace-owned product title did not update.');
$catalog->observe(4,$channel,$normalize(['urunAciklamasi'=>'','images'=>[],'attributes'=>[]]));
$content=$stocks->forKeys(4,[$key],includeContent:true)[$key][0]['content'];
if($content['description']!==''||$content['images']!==[]||$content['attributes']!==[])
    throw new RuntimeException('Explicit removals were ignored.');
echo "Catalog changes, quarantine, recovery, replay and isolation verified.\n";


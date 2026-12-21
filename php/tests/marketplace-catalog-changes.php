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

$merchant=['urunId'=>'31','urunKodu'=>'legacy-123','barkod'=>'merchant-123','aktif'=>false];
$catalog->observe(4,$channel,$normalize($merchant));
$ean='4006381333931';
$alternate='5901234123457';
$item=$normalize($merchant+['ean'=>' '.$ean.' ']);
if($item['barcode']!==$ean||$item['stockBarcode']!=='merchant-123'||$item['sku']!=='legacy-123')
    throw new RuntimeException('PTT read and write identities were mixed.');
$lookup=static fn()=> $db->one("SELECT product_key,sku,evidence,source_quantity FROM inventory_listings WHERE company_id=4 AND provider='PTT AVM' AND remote_id='31'");
$original=$lookup()['product_key'];
$other=$catalog->ingest(4,'n11',['id'=>'other','title'=>'Another card','sku'=>'main','barcode'=>$ean,'quantity'=>3]);
$catalog->observe(4,$channel,$item);
$current=$lookup();
$facts=MarketplaceCatalogChanges::previous($current);
if($current['product_key']!==$original||$current['product_key']===$other||$current['sku']!=='legacy-123'
    ||$facts['pttEan']!==$ean||$facts['sourceBarcode']!==$ean||$facts['barcode']!==$ean
    ||Omnigo\MarketplaceProviderWrites::pttBarcode($db,4,'legacy-123','31')!=='merchant-123')
    throw new RuntimeException('PTT EAN lost or existing card and stock barcode changed.');
$equivalent=$normalize($merchant+['gtin'=>'0'.$ean,'ean'=>(int)$ean]);
if($equivalent['barcode']!=='0'.$ean||$equivalent['pttIdentifierConflict'])throw new RuntimeException('Equivalent identifiers not normalized.');
$catalog->observe(4,$channel,$equivalent);
$beforeConflict=$lookup();
if($events->feed(4,$channel)['open']||MarketplaceCatalogChanges::previous($beforeConflict)['pttGtin']!=='0'.$ean)
    throw new RuntimeException('Equivalent EAN reported as changed.');
$conflict=$normalize($merchant+['ean'=>$ean,'gtin'=>$alternate,'miktar'=>2]);
if(!$conflict['pttIdentifierConflict']||$conflict['barcode']!==''||$conflict['aliases'])throw new RuntimeException('Conflicting identifiers exposed as matchable.');
$catalog->observe(4,$channel,$conflict);
if($lookup()!==$beforeConflict||count($events->feed(4,$channel)['open'])!==1)
    throw new RuntimeException('PTT identity conflict overwrote existing evidence.');
$catalog->observe(4,$channel,$equivalent);
if($events->feed(4,$channel)['open'])throw new RuntimeException('PTT identity review did not resolve.');
$collision=$normalize([...$merchant,'urunId'=>'32','ean'=>$ean,'barkod'=>$alternate]);
if($catalog->ingestNew(4,$channel,$collision)!==null||$catalog->ingestReplay(4,$channel,$collision)!==null
    ||$db->one("SELECT 1 FROM inventory_listings WHERE company_id=4 AND remote_id='32'"))
    throw new RuntimeException('Manual PTT import accepted conflicting product identities.');
$reference=$normalize([...$merchant,'urunId'=>'33','urunKodu'=>'legacy-456','ean'=>'SELLER-CODE']);
$catalog->observe(4,$channel,$reference);
$merchantFacts=json_decode($db->one("SELECT evidence FROM inventory_listings WHERE company_id=4 AND remote_id='33'")['evidence'],true,32,JSON_THROW_ON_ERROR);
if($merchantFacts['pttEan']!=='SELLER-CODE'||$merchantFacts['sourceBarcode']!=='SELLER-CODE'||$merchantFacts['barcode']!=='')
    throw new RuntimeException('Merchant reference treated as valid GTIN.');
$changed=$normalize([...$merchant,'urunId'=>'33','urunKodu'=>'legacy-456','ean'=>'OTHER-CODE']);
if($catalog->ingestReplay(4,$channel,$changed)!==null||
    MarketplaceCatalogChanges::previous($db->one("SELECT * FROM inventory_listings WHERE company_id=4 AND remote_id='33'"))['pttEan']!=='SELLER-CODE')
    throw new RuntimeException('Changed merchant reference was not quarantined.');
$invalid=$normalize($merchant+['ean'=>'4006381333932']);
if($invalid['barcode']!==''||$invalid['pttEan']!=='4006381333932')throw new RuntimeException('Invalid EAN used as product barcode.');
$variant=$normalize($merchant+['gtin'=>$alternate,'ean'=>$ean,'variantListesi'=>[['variantBarkod'=>'VAR1','miktar'=>2]]]);
if($variant['barcode']!=='VAR1'||isset($variant['pttEan'])||isset($variant['pttGtin'])||!$variant['stockHasVariants'])
    throw new RuntimeException('Parent barcode leaked into PTT variant.');
$readbacks=static fn(string $label):array=>array_map(
    static fn(array $row):array=>json_decode($row['after_value'],true,64,JSON_THROW_ON_ERROR),
    $db->all('SELECT after_value FROM audit WHERE company_id=4 AND action=? ORDER BY id',['catalog_readback:'.$label]));
$pazarama=['id'=>'P1','sku'=>'SKU-P1','title'=>'Listing','barcode'=>'','quantity'=>3,'saleActive'=>true,
    'offerPriceCents'=>1000,'sourceContent'=>['images'=>['https://example.org/photo.jpg?rotation=1']]];
$catalog->observe(4,'Pazarama',$pazarama);
$catalog->observe(4,'Pazarama',[...$pazarama,'saleActive'=>null,'sourceContent'=>['images'=>['https://example.org/photo.jpg?rotation=2']]]);
$catalog->observe(4,'Pazarama',$pazarama);
if(count($events->feed(4,'Pazarama')['recent'])!==1)throw new RuntimeException('Pazarama partial pass or signed images caused duplicate changes.');
$catalog->observe(4,'Pazarama',[...$pazarama,'saleActive'=>false,'quantity'=>2,'offerPriceCents'=>900]);
$changes=$events->feed(4,'Pazarama')['recent'][0]['changes'];
if($changes['saleActive']!==['before'=>true,'after'=>false]||$changes['quantity']['after']!==2||$changes['offerPriceCents']['after']!==900)
    throw new RuntimeException('Confirmed closure, price or quantity lost.');

$hb=['id'=>'HB1','sku'=>'SKU-HB1','quantity'=>4,'title'=>'Item','saleActive'=>true,'sourceCatalogId'=>'CAT1'];
$catalog->observe(4,'Hepsiburada',$hb);
$metadata=new Omnigo\InventoryMetadataWriter($db);
$info=['sku'=>'SKU-HB1','hbSku'=>'CAT1','barcode'=>'4006381333931','title'=>'New title','brand'=>'Example','images'=>[],
    'content'=>['description'=>'First','images'=>['https://example.org/image.jpg?private=11']]];
if(!$metadata->apply(4,$info))throw new RuntimeException('HB metadata fixture did not match.');
$info['content']['images']=['https://example.org/image.jpg?private=22'];
$metadata->apply(4,$info);
$info['content']=['description'=>'Second','images'=>[]];
$metadata->apply(4,$info);
$audit=$readbacks('Hepsiburada');
if(count($audit)!==2||$audit[0]['changes']['title']!==['before'=>'Item','after'=>'New title']
    ||$audit[1]['changes']['imageCandidates']!==['before'=>['https://example.org/image.jpg'],'after'=>[]]
    ||!isset($audit[1]['changes']['content.description'])||str_contains(json_encode($audit),'private=')
    ||count($events->feed(4,'Hepsiburada')['recent'])!==1)throw new RuntimeException('HB metadata missing, duplicated or polluted quantity evidence.');

$now=time();
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(4,'integration_pazarama','{}',?)",[gmdate('c',$now-600)]);
$disputed=[...$pazarama,'id'=>'P3','sku'=>'SKU-P3'];
$catalog->observe(4,'Pazarama',$disputed);
$db->run("UPDATE inventory_listings SET observed_at=? WHERE company_id=4 AND provider='Pazarama'",[gmdate('c',$now-330)]);
Omnigo\InventoryProgress::recordVerifiedPass($db,4,'pazarama',$now-400,$now-300);
$events->completedPass(4,'pazarama',$now-120);
if($readbacks('Pazarama'))throw new RuntimeException('Uncorroborated empty pass marked listings as removed.');
$catalog->observe(4,'Pazarama',[...$disputed,'sku'=>'SKU-CHANGED']);
$catalog->observe(4,'Pazarama',[...$pazarama,'id'=>'P2','sku'=>'SKU-P2']);
$db->run("UPDATE records SET updated=? WHERE company_id=4 AND kind='integration_pazarama'",[gmdate('c',$now-200)]);
$events->completedPass(4,'pazarama',$now-120);
if($readbacks('Pazarama'))throw new RuntimeException('A replaced connection caused a false removal.');
$db->run("UPDATE records SET updated=? WHERE company_id=4 AND kind='integration_pazarama'",[gmdate('c',$now-600)]);
$rowsBefore=$db->all("SELECT * FROM inventory_listings WHERE company_id=4 AND provider='Pazarama' ORDER BY listing_key");
Omnigo\InventoryProgress::recordVerifiedPass($db,4,'pazarama',$now-120,$now-60);
Omnigo\InventoryProgress::recordVerifiedPass($db,4,'pazarama',$now-30,$now);
$audit=$readbacks('Pazarama');
if(count($audit)!==1||$audit[0]['listing']!=='P1'||$audit[0]['status']!=='removed'
    ||$audit[0]['changes']['catalogPresent']!==['before'=>true,'after'=>false]
    ||$db->all("SELECT * FROM inventory_listings WHERE company_id=4 AND provider='Pazarama' ORDER BY listing_key")!==$rowsBefore
    ||$db->one("SELECT 1 FROM audit WHERE company_id=5 AND action LIKE 'catalog_readback:%'"))
    throw new RuntimeException('Removal proof, duplicate, data mutation or scope mismatch.');

$label=Omnigo\DirectMarketplaceTransfers::LABELS['ciceksepeti'];
$catalog->observe(4,$label,[...$pazarama,'id'=>'C1','sku'=>'SKU-C1']);
$db->run('UPDATE inventory_listings SET observed_at=? WHERE company_id=4 AND provider=?',[gmdate('c',$now-330),$label]);
$old=['preference_value'=>json_encode(['connectionVersion'=>3,'catalogFullCoverage'=>true,
    'catalogPassStartedAt'=>$now-400,'lastCompletedAt'=>gmdate('c',$now-300)])];
$next=['connectionVersion'=>3,'catalogFullCoverage'=>true,'catalogPassStartedAt'=>$now-120];
foreach([['page'=>2],['catalogFullCoverage'=>false],['connectionVersion'=>4],['catalogPending'=>[['sku'=>'SKU-C1']]]] as $patch)
    $events->directPass(4,$label,$old,[...$next,...$patch]);
if($readbacks($label))throw new RuntimeException('Pending, partial or different connection marked as removed.');
$events->directPass(4,$label,$old,$next);
if(count($readbacks($label))!==1)throw new RuntimeException('Verified direct catalogue removal not reported.');
$seller=['id'=>'seller-1','title'=>'Product','sku'=>'sku-5','barcode'=>'seller-1','quantity'=>2,'saleActive'=>null];
$catalog->observe(5,'idefix',$seller);
$catalog->observe(5,'idefix',[...$seller,'saleActive'=>true]);
if(count($events->feed(5,'idefix')['recent'])!==1)throw new RuntimeException('Initial seller state generated a change notification.');
$catalog->observe(5,'idefix',[...$seller,'saleActive'=>false]);
if(count($events->feed(5,'idefix')['recent'])!==2)throw new RuntimeException('Confirmed seller closure was not reported.');
echo "Catalog changes, quarantine, recovery, replay, metadata, removals and isolation verified.\n";


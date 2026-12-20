<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{Database,InventoryCatalogueAlignment,InventoryCatalog,InventoryProgress,InventoryRead,InventorySchema,InventoryStockCard,MarketplaceListingTransfers};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
MarketplaceListingTransfers::install($db);
$db->run("INSERT INTO companies VALUES (1,'Example'),(2,'Other')");
$catalog=new InventoryCatalog($db);
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$offer=static fn(string $code,string $gtin='8434778029512'):array=>[
    'id'=>'id-'.$code,'sku'=>$code,'title'=>'Kitchen appliance A13','barcode'=>$gtin,
    'stockBarcode'=>$code,'stockHasVariants'=>false,'pttEan'=>$gtin,'quantity'=>4,'saleActive'=>true,
];
$primary=$catalog->ingest(1,'Hepsiburada',$offer('MODEL-3'));
$alias=$catalog->ingest(1,'PTT AVM',$offer('model-3-1010'));
$n11=$catalog->ingest(1,'n11',$offer("MODEL-3\t8434778029512"));
$wrong=$catalog->ingest(1,'PTT AVM',$offer('model-3-22','4006381333931'));
$other=$catalog->ingest(2,'PTT AVM',$offer('model-3-1010'));
$another=$catalog->ingest(1,'PTT AVM',$offer('model-30-2'));
$variant=$catalog->ingest(1,'PTT AVM',[...$offer('model-3-1000'),'stockHasVariants'=>true]);
$nonMerchant=$catalog->ingest(1,'PTT AVM',[...$offer('model-3-1040'),'stockBarcode'=>'123']);
$noGtin=$catalog->ingest(1,'PTT AVM',[...$offer('model-3-007'),'pttEan'=>'']);
$anotherProvider=$catalog->ingest(1,'Trendyol',$offer('MODEL-3-123'));
foreach(['hepsiburada','pttavm','n11','trendyol'] as $code)InventoryProgress::recordVerifiedPass($db,1,$code,time()-60,time());
$alignment=new InventoryCatalogueAlignment($db);
$list=array_fill_keys([$alias,$wrong,$another,$variant,$nonMerchant,$noGtin,$anotherProvider,$n11],$primary);
$plan=$alignment->channelCodes(1,$list);
$assert($plan['mergedCards']===2,'Only one PTT and one n11 offer qualify.');
$assert(InventoryStockCard::primaryKey($db,1,$alias)===$alias,'Preview changed the card.');
try{
    $alignment->channelCodes(1,$list,static function(){throw new RuntimeException('Backup failed');});
    throw new RuntimeException('Expected backup failure');
}catch(RuntimeException $e){$assert($e->getMessage()==='Backup failed','Backup failure was not propagated');}
$assert(InventoryStockCard::primaryKey($db,1,$alias)===$alias,'Backup failure changed the card.');
$saved=null;
$result=$alignment->channelCodes(1,$list,static function($s)use(&$saved){$saved=$s;});
$assert($saved['planHash']===$plan['planHash']&&$result['mergedCards']===2,'Plan was not reproduced');
$assert(InventoryStockCard::primaryKey($db,2,$other)===$other,'Another store was affected');
$assert($alignment->channelCodes(1,$list)['mergedCards']===0,'Not idempotent');
foreach([$alias,$n11] as $key)$assert(InventoryStockCard::primaryKey($db,1,$key)===$primary,'Lost original card resolution');
$catalog->observe(1,'PTT AVM',[...$offer('model-3-1010'),'quantity'=>3]);
$entry=$db->one('SELECT product_key,sku,source_quantity FROM inventory_listings WHERE company_id=1 AND provider=? AND sku=?',['PTT AVM','model-3-1010']);
$assert($entry['product_key']===$primary&&$entry['sku']==='model-3-1010'&&(int)$entry['source_quantity']===3,'The next import broke the association or changed the SKU');
$read=(new InventoryRead($db))->productDetail(1,$alias);
$assert($read['items'][0]['key']===$primary,'Historical link does not open the current card');
$custom=$catalog->ingest(1,'Trendyol',$offer('MODEL-B','B2026SELLER'));
$customAlias=$catalog->ingest(1,'PTT AVM',$offer('model-b-131','B2026SELLER'));
$customWrong=$catalog->ingest(1,'PTT AVM',$offer('model-b-132','B2026OTHER'));
$merchant=$catalog->ingest(1,'Hepsiburada',[...$offer('MODEL-C',''),'sourceCatalogId'=>'CATALOG-A']);
$merchantAlias=$catalog->ingest(1,'PTT AVM',$offer('model-c-133','S2026CODE'));
$proof=[$merchantAlias=>['sku'=>'MODEL-C','hbSku'=>'CATALOG-A','barcode'=>'S2026CODE']];
$review=[$customAlias=>$custom,$customWrong=>$custom,$merchantAlias=>$merchant];
$assert($alignment->channelCodes(1,$review)['mergedCards']===1,'Missing external barcode evidence');
$bad=$proof;
$bad[$merchantAlias]['hbSku']='CATALOG-B';
$assert($alignment->channelCodes(1,$review,null,$bad)['mergedCards']===1,'Wrong catalog identifier accepted');
$submitted=$alignment->channelCodes(1,$review,static function($s)use(&$saved){$saved=$s;},$proof);
$assert($submitted['mergedCards']===2,'Expected merchant barcode matches only');
$assert(InventoryStockCard::primaryKey($db,1,$customWrong)===$customWrong,'Conflicting seller code merged');
$catalog->observe(1,'PTT AVM',[...$offer('model-b-131','B2026SELLER'),'quantity'=>1]);
$lookup=static fn()=>$db->one("SELECT product_key,source_quantity FROM inventory_listings WHERE company_id=1 AND provider='PTT AVM' AND sku='model-b-131'");
$assert($lookup()['product_key']===$custom&&(int)$lookup()['source_quantity']===1,'Next observation detached seller reference');
try{
    $catalog->observe(1,'PTT AVM',[...$offer('model-b-131','B2026SELLER'),'stockBarcode'=>'OTHER']);
}catch(Omnigo\CatalogIdentityConflict $e){}
$assert((int)$lookup()['source_quantity']===1,'Changed write identifier accepted');
echo "Marketplace card codes verified.\n";

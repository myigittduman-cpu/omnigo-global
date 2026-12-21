<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,InventoryCatalog,InventorySchema,InventoryImageFile,InventoryProductContent,MarketplaceListingDefaults};

function checkEditor(bool $ok,string $failure):void
{
    if(!$ok)throw new RuntimeException($failure);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'FIESTA ANKASTRE'),(2,'Vizyona')");
$catalog=new InventoryCatalog($db);
$sku='STORE-123';
$gtin='4006381333931';
$key=$catalog->ingest(1,'Hepsiburada',['id'=>'offer','quantity'=>1,'sku'=>$sku,'barcode'=>$gtin,'title'=>'Kitchen sink',
    'saleActive'=>true,'offerPriceCents'=>120099,'sourceCatalogId'=>'HBCV12345678']);
$card=InventoryProductContent::product($db,1,$key);
$cfg=new InventoryProductContent($db,new InventoryImageFile(sys_get_temp_dir()));
$row=$db->one("SELECT * FROM inventory_listings WHERE company_id=1 AND product_key=?",[$key]);
$add=static function(string $label,array $changes,int $age=60,?string $code=null)use($db,$row,$gtin,$sku):void{
    $copy=array_replace($row,['listing_key'=>hash('sha256',$label),'provider'=>$label,'remote_id'=>'listing-'.$label,
        'observed_at'=>gmdate('c',time()-$age),'sku'=>$code??$sku,'source_quantity'=>2,
        'evidence'=>json_encode(array_replace(['identityVerified'=>true,'barcode'=>$gtin,'saleActive'=>1,
            'offerPriceCents'=>116699],$changes),JSON_THROW_ON_ERROR)]);
    $db->run('INSERT INTO inventory_listings('.implode(',',array_keys($copy)).') VALUES('.implode(',',array_fill(0,count($copy),'?')).')',array_values($copy));
};
$hb=['matchesCard'=>true,'catalogSku'=>'HBCV12345678','prefill'=>['brandId'=>'Test','categoryId'=>'10099','categoryName'=>'Eviye',
    'images'=>['https://cdn.example.org/main.jpg'],'vatRate'=>20]];
$read=static fn(array $data=[]):array=>MarketplaceListingDefaults::read($db,1,$card,$hb,$data);
$add('idefix',['marketplaceBrand'=>['id'=>'432','name'=>'Test'],'listingFields'=>['preparingDay'=>0],
    'sourceContent'=>['description'=>'<b>Stainless</b> sink','categoryId'=>'11553','images'=>['http://localhost/blocked']]]);
$add('Pazarama',['saleActive'=>null,'sourceContent'=>['categoryId'=>'11111111-2222-3333-4444-555555555555'],
    'listingFields'=>['desi'=>8]]);
$add('PTT AVM',['listingFields'=>['categoryId'=>'11155']],45,strtolower($sku).'-62');
$add('Trendyol',['sourceBarcode'=>$sku,'barcode'=>'','sourceContent'=>['categoryId'=>'3456','category'=>'Eviye'],
    'marketplaceBrand'=>['id'=>'536','name'=>'TEST'],'listingFields'=>['origin'=>'TR']]);
$add('Amazon Türkiye',['sourceBarcode'=>'5901234123457','sourceContent'=>['categoryId'=>'1234','description'=>'Foreign record']]);
$add('MediaMarkt Türkiye',['sourceContent'=>['description'=>'Expired']],86401);
$add('Teknosa',['deleted'=>true,'sourceContent'=>['description'=>'Removed']]);
$all=$read();
checkEditor(count($all)===9&&$all['hepsiburadaTerms']===['quantity'=>1,'priceCents'=>120099],'Verified Hepsiburada sale terms should survive an incomplete UI card.');
foreach(['amazontr','mediamarkt','teknosa','pazarama','pttavm','trendyol','idefix'] as $p){
    checkEditor($all[$p]['vatRate']===20&&$all[$p]['brand']==='Test'&&$all[$p]['description']==='Stainless sink'
        &&$all[$p]['images']===['https://cdn.example.org/main.jpg'],'Shared verified information missing for '.$p);
}
checkEditor($all['idefix']['categoryId']==='11553'&&$all['idefix']['brandId']==='432'&&$all['idefix']['submissionFields']['preparingDay']===0,
    'Own brand and same-day preparation should be preserved.');
checkEditor($all['trendyol']['brandId']==='536'&&$all['trendyol']['categoryId']==='3456'&&$all['trendyol']['submissionFields']['origin']==='TR',
    'Only the target can supply its IDs.');
checkEditor($all['pttavm']['brandId']==='Test'&&$all['pttavm']['categoryId']==='11155'&&$all['pttavm']['submissionFields']['desi']===8,
    'Verified PTT EAN and matching package volume are required.');
checkEditor(!isset($all['amazontr']['categoryId'],$all['amazontr']['brandId'])&&$all['amazontr']['priceCents']===120099&&
    $all['amazontr']['quantity']===1&&$all['idefix']['priceCents']===116699,'Do not leak codes or trust a conflicting Amazon source.');
checkEditor(!$read(['variants'=>[['sku'=>'variant']]])&&!MarketplaceListingDefaults::read($db,2,$card,$hb,[]),'Scope or variant guard failed.');
checkEditor(!$db->one('SELECT 1 FROM inventory_product_content'),'Reading suggestions must not persist any new drafts.');
$colorKey=MarketplaceListingDefaults::colorKey(1,$key);
$review=['company'=>1,'product'=>$key,'sku'=>$sku,'gtin'=>str_pad($gtin,14,'0',STR_PAD_LEFT),'brand'=>'Test',
    'sources'=>['https://one.example.org/a','https://two.example.org/b'],'color'=>'Paslanmaz çelik'];
$db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[$colorKey,json_encode($review,JSON_THROW_ON_ERROR)]);
checkEditor($read()['pazarama']['color']==='Inox'&&$read()['trendyol']['color']==='Inox','Verified finish must be tied to this exact card.');
foreach([['company'=>2],['product'=>'other'],['sku'=>'other'],['brand'=>'other'],['gtin'=>'00000000000000'],
    ['sources'=>['https://one.example.org/a','https://one.example.org/b']],['color'=>'Diğer']] as $change){
    $db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',
        [json_encode(array_replace($review,$change),JSON_THROW_ON_ERROR),$colorKey]);
    checkEditor(!isset($read()['trendyol']['color']),'Inconclusive evidence cannot fill a color.');
}
$db->run('UPDATE application_preferences SET preference_value=? WHERE preference_key=?',[json_encode($review,JSON_THROW_ON_ERROR),$colorKey]);
$add('n11',['sourceContent'=>['attributes'=>['Renk'=>'Krem']]]);
checkEditor($read()['trendyol']['color']==='Krem','An explicit color on the matching active product has priority.');
$db->run("DELETE FROM inventory_listings WHERE company_id=1 AND provider IN ('Pazarama','idefix')");
$add('idefix',['sourceContent'=>['attributes'=>['Renk'=>'Beyaz']]]);
$partial=$read();
checkEditor(!isset($partial['trendyol']['color']),'Conflicting market colors cannot be resolved by an older review.');
checkEditor(!isset($partial['hepsiburada']['description'])&&$partial['idefix']['submissionFields']['preparingDay']===3&&!isset($partial['pttavm']['submissionFields']['desi'])&&!isset($partial['idefix']['brandId']),
    'Never invent missing physical volume, brand codes or a description.');
echo "Marketplace listing defaults verified.\n";

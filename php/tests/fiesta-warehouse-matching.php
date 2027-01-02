<?php
declare(strict_types=1);
use Omnigo\{Database,FiestaParasutInventory as Inventory,FiestaParasutStockSync as Sync,MarketplaceStockGateway};
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';

function verifyPair(bool $ok,string $case):void
{
    if(!$ok)throw new RuntimeException($case);
    echo 'PASS '.$case.PHP_EOL;
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec("CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,product_key TEXT,listing_key TEXT,
    remote_id TEXT,sku TEXT,source_quantity INTEGER,evidence TEXT,observed_at TEXT);
    CREATE TABLE marketplace_stock_requests(company_id INTEGER,listing_key TEXT,state TEXT);
    CREATE TABLE marketplace_price_jobs(company_id INTEGER,listing_key TEXT,state TEXT)");
$native=hash('sha256','fiesta:parasut:11');
$other=hash('sha256','fiesta:parasut:12');
$card=['key'=>$native,'parasutId'=>'11','sku'=>'AB12','barcode'=>'12345','quantity'=>4,'available'=>4,'archived'=>false,'inWarehouse'=>true,'reasons'=>[]];
$stock=['company'=>4,'time'=>time(),'stats'=>['total'=>2],'rows'=>[
    $native=>$card,$other=>['key'=>$other,'parasutId'=>'12','sku'=>'CD34','barcode'=>'98765']+$card]];
$gateway=new class implements MarketplaceStockGateway {
    public int $writes=0;
    public array $live=['merchantSku'=>'AB12','remoteIds'=>['HB-1','listing'],'hepsiburadaSku'=>'HB-1','listingId'=>'listing',
        'quantity'=>5,'saleActive'=>true,'barcode'=>'12345'];
    public function read(array $configuration,string $sku,int $deadline):array{return $this->live;}
    public function submit(array $configuration,array $listing,int $quantity,int $deadline):string{
        ++$this->writes;
        $this->live['quantity']=$quantity;
        return 'receipt';
    }
    public function status(array $configuration,string $receipt,int $deadline):string{return 'done';}
};
$sync=new Sync($db,static fn()=>[$gateway,['enabled'=>true]],true);
$seed=static function(array $values=[],array $evidence=[],int $company=4)use($db,$native):void{
    $evidence+=['identityVerified'=>true,'skuConfirmed'=>true,'saleActive'=>true,'sourceBarcode'=>'12345','sourceCatalogId'=>'HB-1'];
    $row=$values+['provider'=>'n11','key'=>$native,'sku'=>'AB12','remote'=>'listing'];
    $db->run('INSERT INTO inventory_listings VALUES(?,?,?,?,?,?,?,?,?)',[$company,$row['provider'],$row['key'],
        hash('sha256',$row['remote']),$row['remote'],$row['sku'],5,json_encode($evidence,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$check=static function(string $case,bool $valid,string $provider='n11',string $label='n11')use($db,$stock,$native,$sync):void{
    $all=Inventory::links($db,$stock,[$label]);
    $filtered=Inventory::links($db,$stock,[$label],[$native]);
    $rows=Inventory::offerRows($db,$stock['rows'],[$label],[$native],stockJobs:true,priceJobs:true);
    $target=array_column($sync->targets($stock['rows'],[11=>4],[],'invoice'),null,'provider')[$provider];
    verifyPair($all===$filtered&&isset($all[$native][$label])===$valid&&
        (($rows[$native][$label]['state']??null)==='matched')===$valid&&($target['state']==='ready')===$valid,$case);
    $db->run('DELETE FROM inventory_listings');
};
$seed(['provider'=>'PTT AVM'],['stockBarcode'=>'AB12','pttEan'=>'12345']);$check('PTT write alias and matching EAN',true,'pttavm','PTT AVM');
$seed(['provider'=>'PTT AVM'],['stockBarcode'=>'AB12','pttEan'=>'12346']);$check('PTT write alias never hides EAN conflict',false,'pttavm','PTT AVM');
$seed();$seed(company:8);$check('same card in another store isolated',true);
$seed(['key'=>$other]);$check('other active card conflict',false);
$seed([],['verifiedOfferCard'=>['target'=>$other,'sku'=>'AB12']]);$check('nested active card conflict',false);
$seed([],['verifiedOfferCard'=>['target'=>$native,'sku'=>'AB12','barcode'=>'222']]);$check('nested conflicting barcode',false);
$seed(['key'=>hash('sha256','retired')]);$check('retired address bound only to the current exact SKU',true);
$seed(['key'=>hash('sha256','retired'),'sku'=>'unused']);$check('retired SKU never resurfaces',false);
$seed(['sku'=>'']);$check('missing SKU',false);
$seed(['remote'=>'order-sku:old']);$check('order placeholder',false);
$seed(['remote'=>'catalog-koctas:old']);$check('catalogue placeholder',false);
$seed();$seed(['sku'=>' ab12 ','remote'=>'other']);$check('trimmed duplicate seller code',false);
$seed();$seed(['remote'=>'other'],['skuConfirmed'=>false]);$check('second unconfirmed offer',false);
foreach(['deleted'=>true,'catalogRemoved'=>true,'skuConfirmed'=>false,'identityVerified'=>false,'observedSellerSku'=>'DIFFERENT',
    'sourceBarcode'=>'999','metadataBarcode'=>'000','barcode'=>'222','catalogBarcode'=>'100','gtin'=>'123','ean'=>'222','stockBarcode'=>'333'] as $key=>$value){
    $seed([],[$key=>$value]);$check('conflicting '.$key,false);
}
$seed(['provider'=>'Pazarama','remote'=>'777']);$check('remote barcode conflict',false,'pazarama','Pazarama');
$seed(['sku'=>'fırın-ş']);
$tr=$stock;
$tr['rows'][$native]['sku']='fırın-ş';
verifyPair(isset(Inventory::links($db,$tr,['n11'],[$native])[$native]['n11']),'Turkish lowercase SKU in scoped read');
$db->run('DELETE FROM inventory_listings');
$seed([],['barcode'=>'888']);
verifyPair(array_column($sync->targets($stock['rows'],[11=>4],[],'invoice'),null,'provider')['n11']['state']==='barcode','barcode diagnostic');
$db->run('DELETE FROM inventory_listings');
$seed(['provider'=>'Hepsiburada']);
$target=array_column($sync->targets($stock['rows'],[11=>4],[],'invoice'),null,'provider')['hepsiburada'];
$claim=static function(array $target):void{if($target['state']!=='sending')throw new RuntimeException('claim');};
$gateway->live['listingId']='changed';
verifyPair($sync->advance($target,$claim,time()+20)['state']==='blocked'&&!$gateway->writes,'invoice HB listing ID changed');
$gateway->live['listingId']='listing';
$gateway->live['hepsiburadaSku']='other';
verifyPair($sync->advance($target,$claim,time()+20)['state']==='blocked'&&!$gateway->writes,'invoice HB catalog SKU changed');
$gateway->live['hepsiburadaSku']='HB-1';
$gateway->live['barcode']='changed';
verifyPair($sync->advance($target,$claim,time()+20)['state']==='blocked'&&!$gateway->writes,'invoice changed live barcode');
$gateway->live['barcode']='12345';
$sent=$sync->advance($target,$claim,time()+20);
$verified=$sync->advance($sent,$claim,time()+20);
verifyPair($verified['state']==='verified'&&$gateway->writes===1&&$sync->advance($verified,$claim,time()+20)===$verified,
    'invoice one submit and verified readback');
verifyPair((int)$db->one('SELECT source_quantity FROM inventory_listings')['source_quantity']===5,
    'destination lookup cannot change the retained listing');

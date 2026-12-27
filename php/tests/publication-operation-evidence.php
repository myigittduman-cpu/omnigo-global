<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectListingRoutes,DirectMarketplaceReadClient,MarketplaceListingTransfers,MarketplacePriceQueue,
    MarketplacePublicationQueue,MarketplaceStockJob,MarketplaceStockSchema,PublicationOperationEvidence,StockGatewayReceipt};

function evidenceCheck(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
if($schema===false)throw new RuntimeException('Fixture schema unavailable.');
$db->pdo->exec($schema);
$db->run("INSERT INTO companies VALUES(7,'FIESTA ANKASTRE'),(8,'OTHER')");
foreach(MarketplaceStockJob::CHANNELS as $provider=>$_){
    if(isset(MarketplaceStockJob::DIRECT_WRITES[$provider]))
        $db->run("INSERT INTO application_preferences VALUES(?,'{}',3,1)",['direct_marketplace:7:'.$provider]);
    else $db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(7,?,'{}',3,?)",
        ['integration_'.$provider,gmdate('c')]);
}
$read=static fn():array=>PublicationOperationEvidence::read($db,7);
$base=$read();
evidenceCheck(count($base)===11&&!isset($base['shopify'])&&PublicationOperationEvidence::read($db,8)===[],
    'Only the exact store and supported channels can be inspected.');
evidenceCheck($base['amazontr']['offer']==='unverified'&&$base['koctas']['listing']==='unsupported'&&
    $base['idefix']['offer']==='unsupported'&&$base['trendyol']['open']==='unsupported'&&
    $base['n11']['stock']==='unverified','Missing optional tables must never verify a write.');
MarketplacePublicationQueue::install($db);
MarketplaceStockSchema::install($db);
(new MarketplacePriceQueue($db))->install();
MarketplaceListingTransfers::install($db);
$barcode='8421152151167';
$sku='SAMPLE';
$add=static function(string $provider,array $payload,string $receipt,string $state='approved',int $version=3,int $company=7)
    use($db,$barcode):void{
    $db->run("INSERT OR REPLACE INTO marketplace_publications VALUES(?,?,?,'key',1,?,?,?, ?,0,1)",
        [$company,$provider,$barcode,$version,json_encode($payload,JSON_THROW_ON_ERROR),$state,$receipt]);
};
$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$asin='B000000001';
$amazon=compact('sku','barcode')+['expectedAsin'=>$asin,'offerBrand'=>'Sample','previewId'=>'PREVIEW',
    'data'=>['requirements'=>'LISTING_OFFER_ONLY','productType'=>'PRODUCT','attributes'=>[
        'merchant_suggested_asin'=>[['value'=>$asin]],'fulfillment_availability'=>[['quantity'=>1]],
        'purchasable_offer'=>[['currency'=>'TRY','marketplace_id'=>$market,'our_price'=>[['schedule'=>[['value_with_tax'=>10]]]]]],
    ]]];
$add('amazontr',$amazon,'PREVIEW');
$add('idefix',['barcode'=>$barcode,'vendorStockCode'=>$sku],'BATCH','approved',2);
$add('idefix',['barcode'=>$barcode,'vendorStockCode'=>$sku],'BATCH','approved',3,8);
$offer=['shop_sku'=>$sku,'product_id'=>$barcode,'product_id_type'=>'EAN','quantity'=>1];
$koctas=$offer+['matchFingerprint'=>str_repeat('a',64)];
$add('koctas',$koctas,'catalog-review');
$mirakl=compact('sku','barcode')+['data'=>['offer'=>$offer,'columns'=>['TITLE'=>'Example']]];
$add('mediamarkt',$mirakl,'catalog-exists');
$add('teknosa',$mirakl,StockGatewayReceipt::make('123','seller','id',2));
evidenceCheck($read()===$base,'Previews, stale versions, foreign companies, wrong quantities and lookup markers are not write receipts.');
$receipt=StockGatewayReceipt::make('123','seller','id',1);
$add('amazontr',$amazon,'SUBMISSION');
$add('koctas',$koctas,$receipt);
$add('mediamarkt',$mirakl,$receipt);
$add('teknosa',$mirakl,'BATCH','rejected');
$add('idefix',['barcode'=>$barcode,'vendorStockCode'=>$sku],'BATCH','waiting');
$result=$read();
foreach(['amazontr','koctas','mediamarkt'] as $provider)
    evidenceCheck($result[$provider]['offer']==='verified'&&$result[$provider]['listing']!=='verified',
        'An existing product offer must never prove a new catalog submission.');
evidenceCheck($result['teknosa']['listing']==='rejected'&&$result['idefix']['listing']==='pending',
    'Catalog rejection and pending status must stay separate.');
evidenceCheck(!DirectListingRoutes::approved($db,7,'amazontr',3),'An offer must not grant product creation access.');
$add('amazontr',compact('sku','barcode')+['data'=>['requirements'=>'LISTING','attributes'=>[
    'externally_assigned_product_identifier'=>[['marketplace_id'=>$market,'value'=>$barcode]]]]],'SUBMISSION2');
$add('idefix',['barcode'=>$barcode,'vendorStockCode'=>$sku],'BATCH');
$result=$read();
evidenceCheck($result['amazontr']['listing']==='verified'&&$result['amazontr']['offer']==='unverified'&&
    $result['idefix']['listing']==='verified','Only the recorded operation can be verified.');
$stock=static function(string $id,string $state,?string $receipt,int $at,int $version=3)use($db):void{
    $db->run("INSERT INTO marketplace_stock_requests(company_id,request_id,product_key,listing_key,sku,remote_id,quantity,
        source_quantity,connection_version,request_hash,state,receipt_id,actor_id,created,updated)
        VALUES(7,?,'key','listing','sku','id',2,1,?,'hash',?,?,1,?,?)",[$id,$version,$state,$receipt,gmdate('c',$at),gmdate('c',$at)]);
};
$stock('pilot:n11:001','succeeded','changed',1);
$stock('pilot:n11:002','accepted','pending',2);
$stock('pilot:n11:003','succeeded','other',3,2);
$stock('pilot:idefix:001','succeeded',null,1);
$stock('legacy','succeeded','changed',1);
$price=static function(int $time,string $state,?string $receipt,string $message='')use($db):void{
    $db->run("INSERT INTO marketplace_price_jobs(company_id,request_id,listing_key,product_key,provider,sku,remote_id,price,
        actor_id,connection_version,state,due,created,receipt,message)
        VALUES(7,?,'listing','key','amazontr','sku','id',100,1,3,?,0,?,?,?)",['id'.$time,$state,$time,$receipt,$message]);
};
$price(1,'succeeded','OK');
$price(2,'failed',null,'Pazaryeri fiyat güncellemesini reddetti.');
$sale=static function(bool $active,int $created,int $version,array $details=[])use($db):void{
    $payload=['sale'=>['provider'=>'n11','sku'=>'sku','connectionVersion'=>$version,'active'=>$active]+$details,
        'lines'=>[['provider'=>'n11','state'=>'succeeded','details'=>[['kind'=>'sale','sku'=>'sku','state'=>'succeeded']]]]];
    $db->run("INSERT INTO marketplace_listing_transfers VALUES(7,?,'key',1,NULL,NULL,?,1,0,?)",
        ['id'.$created,json_encode($payload,JSON_THROW_ON_ERROR),$created]);
};
$sale(true,1,3,['receipt'=>'open']);
$sale(false,2,3);
$sale(false,3,2,['receipt'=>'closed']);
$result=$read();
evidenceCheck($result['n11']['stock']==='pending'&&$result['hepsiburada']['stock']==='verified'&&
    $result['idefix']['stock']==='unchanged'&&$result['amazontr']['price']==='rejected',
    'Latest current-version price and stock evidence must distinguish a no-op from an actual write.');
evidenceCheck($result['n11']['open']==='verified'&&$result['n11']['close']==='unchanged',
    'Opening a sale does not prove closing a sale.');
$price(3,'failed',null,'Kullanıcı isteğiyle fiyat gönderimi durduruldu.');
evidenceCheck($read()['amazontr']['price']==='rejected','A cancelled unsent job must preserve the previous provider outcome.');
$price(4,'failed','receipt','Kullanıcı isteğiyle fiyat gönderimi durduruldu.');
evidenceCheck($read()['amazontr']['price']==='failed','A receipt must never be filtered as an unsent cancellation.');
$price(5,'failed',null,'Yerel kontrol başarısız.');
evidenceCheck($read()['amazontr']['price']==='failed','A local failure is not a remote denial.');
$db->run("UPDATE application_preferences SET version=4 WHERE preference_key='direct_marketplace:7:amazontr'");
$before=$db->one('SELECT total_changes() AS total');
$result=$read();
evidenceCheck($result['amazontr']['listing']==='unverified'&&$result['amazontr']['price']==='unverified',
    'Connection changes invalidate old evidence.');
evidenceCheck($db->one('SELECT total_changes() AS total')===$before,'The check must not perform any writes.');
echo "Publication operation evidence OK\n";

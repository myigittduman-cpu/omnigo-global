<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AmazonListingConfirmation,Database,DirectListingRoutes,DirectMarketplaceReadClient,InventorySchema,MarketplacePublicationAccess,MarketplacePublicationQueue};

/** This process never accesses the live store or an HTTP transport. */
final class PreviewStoreFixture
{
    public static int $version=3;
    public static string $seller='ATEST';
    public function __construct(Database $db){}
    public function version(int $company,string $provider):?int{return $company===4&&$provider==='amazontr'?self::$version:null;}
    public function read(int $company,string $provider):?array
    {
        if($this->version($company,$provider)===null)throw new RuntimeException('Unexpected store.');
        return ['version'=>self::$version,'fields'=>['sellerId'=>self::$seller,'clientId'=>'test','clientSecret'=>'test','refreshToken'=>'test']];
    }
}
final class PreviewTransportFixture
{
    public const PROVIDERS=['amazontr'];
    public static array $submitted=[];
    public function __construct(string $provider,array $config,int $deadline){}
    public function submit(array $payload):string
    {
        self::$submitted[]=$payload;
        return 'fixture-receipt';
    }
    public function review(string $receipt,array $payload):string{return 'approved';}
}
class_alias(PreviewStoreFixture::class,Omnigo\DirectMarketplaceStore::class);
class_alias(PreviewTransportFixture::class,Omnigo\DirectListingPublication::class);
function expectPreview(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}
function blockedPreview(Closure $call,string $message):void
{
    try{$call();}catch(DomainException|InvalidArgumentException|OutOfBoundsException){return;}
    throw new RuntimeException('Unexpected authorization: '.$message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
$db->run('CREATE TABLE IF NOT EXISTS account_profiles(user_id INT PRIMARY KEY,deleted_at TEXT)');
InventorySchema::install($db);
MarketplacePublicationQueue::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(5,'VİZYONA'),(6,'TERZİOĞLU SHOP')");
$db->run("INSERT INTO users VALUES(1,'a@test','A','','admin',NULL),(2,'b@test','B','','admin',NULL),(3,'c@test','C','','client',4)");
$queue=new MarketplacePublicationQueue($db);
$key=hash('sha256','fixture');
$ean='8421152151167';
$sku='TEST-SKU';
$market=DirectMarketplaceReadClient::AMAZON_TURKEY;
$asin='B123TEST00';
$db->run("INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES (4,?,'Ürün',?,?,'',?)",
    [$key,$sku,$ean,gmdate('c')]);
$attr=['fulfillment_availability'=>[['fulfillment_channel_code'=>'DEFAULT','quantity'=>3]],
    'purchasable_offer'=>[['marketplace_id'=>$market,'currency'=>'TRY','audience'=>'ALL','our_price'=>[['schedule'=>[['value_with_tax'=>1499.01]]]]]]];
$offer=['sku'=>$sku,'barcode'=>$ean,'expectedAsin'=>$asin,'offerBrand'=>'TEKA','offerTitle'=>'Fixture','previewId'=>'checked-1',
    'data'=>['productType'=>'PRODUCT','requirements'=>'LISTING_OFFER_ONLY','attributes'=>[
        'condition_type'=>[['value'=>'new_new','marketplace_id'=>$market]],'merchant_suggested_asin'=>[['value'=>$asin,'marketplace_id'=>$market]],...$attr]],
    'imageCount'=>0];
$full=['sku'=>$sku,'barcode'=>$ean,'imageCount'=>1,
    'data'=>['productType'=>'SINK','requirements'=>'LISTING','attributes'=>[
        'item_name'=>[['value'=>'Fixture','marketplace_id'=>$market]],
        'externally_assigned_product_identifier'=>[['marketplace_id'=>$market,'type'=>'ean','value'=>$ean]],
        'main_product_image_locator'=>[['media_location'=>'https://example.org/a.jpg','marketplace_id'=>$market]],...$attr]]];
$grant=['companyId'=>4,'actorId'=>1,'connectionVersion'=>3,'sellerId'=>'ATEST','approved'=>true,'integrator'=>'omnigo_dev',
    'basis'=>'amazon_validation_preview','scope'=>'LISTING_OFFER_ONLY','offers'=>[hash('sha256','another historical offer')]];
$grantKey=MarketplacePublicationAccess::preferenceKey(4,'amazontr');
$db->run('INSERT INTO application_preferences VALUES(?,?,1,?)',[$grantKey,json_encode($grant),time()]);
$available=static fn(int $company=4,int $actor=1):bool=>AmazonListingConfirmation::available($db,$company,$actor);
expectPreview($available()&&!$available(4,2)&&!$available(4,3)&&!$available(5)&&!$available(6),'Owner and role isolation.');
expectPreview(!DirectListingRoutes::approved($db,4,'amazontr',3),'An offer-only grant must not become general approval.');
$db->run('INSERT INTO account_controls VALUES(1,0)');
expectPreview(!$available(),'Disabled administrator.');
$db->run('UPDATE account_controls SET active=1');
PreviewStoreFixture::$seller='OTHER';
expectPreview(!$available(),'Wrong seller.');
PreviewStoreFixture::$seller='ATEST';
$issue=static fn(array $payload,string $submission,int $version=0):string=>AmazonListingConfirmation::issue($db,4,1,$key,$version,$payload,$submission,3,'ATEST');
$submit=static fn(array $input):array=>$queue->enqueueConfirmedAmazon(4,$key,1,$input);
blockedPreview(fn()=>$issue($offer,'wrong-preview'),'offer id');
blockedPreview(fn()=>$issue($full,'checked-2'),'unsaved listing');
blockedPreview(fn()=>AmazonListingConfirmation::issue($db,4,1,$key,0,$offer,'checked-1',2,'ATEST'),'rotated during validation');
$first=$issue($offer,'checked-1');
$token=$issue($offer,'checked-1');
$input=['action'=>'amazon-offer-submit','provider'=>'amazontr','confirmed'=>true,'fingerprint'=>$token,
    'version'=>0,'asin'=>$asin,'quantity'=>3,'priceCents'=>149901,'brand'=>'TEKA'];
foreach(['fingerprint'=>$first,'version'=>1,'action'=>'submit','confirmed'=>false,'asin'=>'B999TEST00','priceCents'=>999,
    'quantity'=>2,'brand'=>'OTHER','payload'=>$offer,'provider'=>'n11','submissionId'=>'different'] as $field=>$value)
    blockedPreview(fn()=>$submit([$field=>$value]+$input),'wrong '.$field);
blockedPreview(fn()=>$queue->enqueueConfirmedAmazon(4,$key,2,$input),'other actor');
blockedPreview(fn()=>$queue->enqueueConfirmedAmazon(4,hash('sha256','different'),1,$input),'other product');
$db->run("UPDATE inventory_products SET sku='REPLACED'");
blockedPreview(fn()=>$submit($input),'changed seller SKU');
$db->run('UPDATE inventory_products SET sku=?',[$sku]);
$db->run("UPDATE application_preferences SET preference_value=json_set(preference_value,'$.proof.issuedAt',CAST(? AS INTEGER)) WHERE preference_key LIKE 'amazon-preview:%'",[time()-601]);
blockedPreview(fn()=>$submit($input),'expired preview');
$input['fingerprint']=$issue($offer,'checked-1');
expectPreview($submit($input)['state']==='queued','Server offer must be queued.');
blockedPreview(fn()=>$submit($input),'consumed preview');
blockedPreview(fn()=>$issue($offer,'checked-1'),'existing job');
$job=static fn():array=>$db->one("SELECT * FROM marketplace_publications WHERE company_id=4 AND provider='amazontr'");
$dispatch=static fn():bool=>$queue->dispatchQueued(4,$key,'amazontr',time()+30);
$agePreview=static function()use($db,$job):void{
    $old=time()-1200;
    $payload=json_decode($job()['payload'],true,64,JSON_THROW_ON_ERROR);
    $payload['_amazonConfirmation']['issuedAt']=$old;
    $db->run('UPDATE marketplace_publications SET payload=?,due=0,created=?',[json_encode($payload,JSON_THROW_ON_ERROR),$old+1]);
    $db->run("UPDATE application_preferences SET preference_value=? WHERE preference_key LIKE 'amazon-preview:%'",
        [json_encode(['proof'=>$payload['_amazonConfirmation'],'confirmedAt'=>$old+1],JSON_THROW_ON_ERROR)]);
};
expectPreview($dispatch()&&$job()['state']==='waiting'&&count(PreviewTransportFixture::$submitted)===1,'Worker should submit one confirmed offer.');
$sent=PreviewTransportFixture::$submitted[0];unset($sent['_amazonConfirmation']);
expectPreview($sent===$offer,'Original payload only.');
$db->run('DELETE FROM marketplace_publications');
$draft=['provider'=>'amazontr','categoryId'=>'SINK','title'=>'Fixture','quantity'=>3,'priceCents'=>149901];
$db->run('INSERT INTO inventory_product_content VALUES(4,?,?,7)',[$key,json_encode(['listingDrafts'=>['amazontr'=>$draft]])]);
$fullInput=['action'=>'submit','provider'=>'amazontr','confirmed'=>true,'version'=>7,'submissionId'=>'checked-2'];
foreach(['modified','draft','seller','expired','success'] as $mode){
    $fullInput['fingerprint']=$issue($full,'checked-2',7);
    blockedPreview(fn()=>$submit(['submissionId'=>'other']+$fullInput),'full receipt');
    expectPreview($submit($fullInput)['state']==='queued','Full listing queued.');
    if($mode==='modified'){
        $tampered=json_decode($job()['payload'],true,64,JSON_THROW_ON_ERROR);
        $tampered['data']['attributes']['main_product_image_locator'][0]['media_location']='https://example.org/replaced.jpg';
        $db->run('UPDATE marketplace_publications SET payload=?',[json_encode($tampered)]);
    }
    if($mode==='draft')$db->run('UPDATE inventory_product_content SET version=8');
    if($mode==='seller')PreviewStoreFixture::$version=4;
    if($mode==='expired')$agePreview();
    expectPreview($dispatch(),'Worker must lease the requested row.');
    PreviewStoreFixture::$version=3;
    $db->run('UPDATE inventory_product_content SET version=7');
    if($mode!=='success'){
        expectPreview($job()['state']==='rejected'&&count(PreviewTransportFixture::$submitted)===1,'Stale or modified payload must be rejected.');
        $db->run('DELETE FROM marketplace_publications');
    }
}
expectPreview($job()['state']==='waiting'&&count(PreviewTransportFixture::$submitted)===2,'Exactly one full listing queued and sent.');
$sent=PreviewTransportFixture::$submitted[1];unset($sent['_amazonConfirmation']);
expectPreview($sent===$full&&MarketplacePublicationAccess::read($db,4,'amazontr')===$grant,'Catalog content must match the original validation, grant unchanged.');
$agePreview();
expectPreview($queue->tick(time()+30)&&$job()['state']==='approved'&&count(PreviewTransportFixture::$submitted)===2,
    'Expired confirmation must preserve read-only tracking and never submit again.');
echo "Amazon tek ürün onayı, mağaza, taslak, koşul ve kuyruk kontrolleri doğrulandı. Canlı gönderim yapılmadı.\n";

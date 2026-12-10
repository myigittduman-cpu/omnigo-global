<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DirectMarketplaceConnections,DirectMarketplaceReadClient,DirectMarketplaceStore,DirectMarketplaceSyncAdapter,HttpError,InventoryCatalog,InventorySchema,MarketplaceCatalogChanges,RecentOrderSchema};
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
RecentOrderSchema::install($db);
$db->run("INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(1,'Vizyona'),(5,'Other')");
$db->run("INSERT INTO users VALUES(1,'admin@example.test','Test','-', 'admin',NULL)");
$db->run('INSERT INTO inventory_tracking(company_id,started_at) VALUES(4,?)',[gmdate('c')]);
$key=tempnam(sys_get_temp_dir(),'shop-test');
file_put_contents($key,random_bytes(32));
try{
    $store=new DirectMarketplaceStore($db,$key);
    $probe=new DirectMarketplaceReadClient(static fn($url)=>str_ends_with($url,'/access_token')
        ?['access_token'=>'test']:['data'=>['location'=>['id'=>'gid://shopify/Location/2','isActive'=>true]]]);
    $connections=new DirectMarketplaceConnections($db,$store,$probe);
    check(!in_array('shopify',array_column($connections->listing(1),'provider'),true),'Vizyona visibility');
    try{$connections->status(1,'shopify');throw new RuntimeException('Vizyona route');}catch(HttpError $e){check($e->getCode()===404,'Store scope');}
    $actor=['id'=>1,'role'=>'admin'];
    $connections->saveStore(4,'shopify',['action'=>'add','storeName'=>'Fixture','version'=>0],$actor);
    $fields=['shopDomain'=>'fixture.myshopify.com','locationId'=>'2','clientId'=>'test','clientSecret'=>'fixture-secret'];
    $connections->saveAndSchedule(4,'shopify',$fields+['version'=>1],$actor);
    check(in_array('shopify',array_column($connections->listing(5),'provider'),true),'Customer opt-in');
    $connections->saveStore(5,'shopify',['action'=>'add','storeName'=>'Other','version'=>0],$actor);
    try{$connections->saveAndSchedule(5,'shopify',$fields+['version'=>1],$actor);throw new RuntimeException('Shared store');}
    catch(HttpError $e){check($e->getCode()===409,'Shop already linked');}
    $catalog=new InventoryCatalog($db);
    $card=$catalog->ingest(4,'n11',['id'=>'source','title'=>'Existing','sku'=>'AAA','barcode'=>'4006381333931','quantity'=>4]);
    $end=['hasNextPage'=>false,'endCursor'=>null];
    $variant=['id'=>'gid://shopify/ProductVariant/1','displayName'=>'Fixture','sku'=>'AAA','barcode'=>'4006381333931','price'=>'25.81',
        'inventoryItem'=>['inventoryLevel'=>['quantities'=>[['quantity'=>3]]]]];
    $transport=static function($url,$headers,$deadline,$body)use($end,$variant){
        if(str_ends_with($url,'/access_token'))return ['access_token'=>'fixture-token'];
        $request=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        if(str_contains($request['query'],'productVariants')){
            check($request['variables']['id']==='gid://shopify/Location/2','Warehouse scope');
            return ['data'=>['shop'=>['currencyCode'=>'TRY'],'productVariants'=>['pageInfo'=>$end,'nodes'=>[
                [...$variant,'id'=>'unmatched','sku'=>'Other','barcode'=>''],[...$variant,'id'=>'conflict','barcode'=>'12345670'],$variant]]]];
        }
        $line=['id'=>'line-1','title'=>'Fixture','sku'=>'AAA','quantity'=>2];
        if(str_contains($request['query'],'order(id:'))return ['data'=>['order'=>['lineItems'=>['pageInfo'=>$end,'nodes'=>[[...$line,'id'=>'line-2']]]]]];
        return ['data'=>['orders'=>['pageInfo'=>$end,'nodes'=>[['id'=>'gid://shopify/Order/1','name'=>'#1001','createdAt'=>'2026-01-01T00:00:00Z',
            'cancelledAt'=>null,'displayFulfillmentStatus'=>'UNFULFILLED','currentTotalPriceSet'=>['shopMoney'=>['amount'=>'51.62','currencyCode'=>'TRY']],
            'lineItems'=>['pageInfo'=>['hasNextPage'=>true,'endCursor'=>'abc'],'nodes'=>[$line]]]]]]];
    };
    foreach(['orders','stock','orders','stock'] as $type){
        (new DirectMarketplaceSyncAdapter($db,$store,'shopify',$type,new DirectMarketplaceReadClient($transport)))->syncReadOnly(4,time()+30);
    }
    $orders=$db->all("SELECT payload FROM recent_orders WHERE provider='shopify'");
    check(json_decode($orders[0]['payload'],true)['orderNumbers']===['#1001'],'Order display number');
    check(count($orders)===1 && count(json_decode($orders[0]['payload'],true)['products'])===2,'Order pagination/replay');
    $links=$db->all("SELECT * FROM inventory_listings WHERE provider='Shopify'");
    check(count($links)===1 && $links[0]['product_key']===$card && (int)$links[0]['source_quantity']===3
        && json_decode($links[0]['evidence'],true)['offerPriceCents']===2581,'Variant quantity/price');
    check(count($db->all('SELECT product_key FROM inventory_products'))===1,'Unexpected card');
    check(count((new MarketplaceCatalogChanges($db))->feed(4,'Shopify')['open'])===2,'Missing quarantine');
    echo "Shopify: orders, pagination, replay, stock, price, review and pilot scope OK.\n";
}finally{unlink($key);}

<?php
declare(strict_types=1);
namespace Omnigo;

// CLI only. All storage, company rows, seller grants and listing addresses are synthetic.
if(PHP_SAPI!=='cli'||$argc>2)throw new \InvalidArgumentException('php regression.php [candidate-php-src]');
set_error_handler(static function(int $level,string $message,string $file,int $line):bool{
    if(!(error_reporting()&$level))return false;
    throw new \ErrorException($message,0,$level,$file,$line);
});
foreach(['OMNIGO_STORAGE_PROVIDER','OMNIGO_STORAGE_KEY_SHA256'] as $name){
    if(!putenv($name))throw new \RuntimeException('Storage isolation failed.');
}

// Replace only HTTP termination, account grants, visible channels and the non-Fiesta destination.
final class HttpError extends \RuntimeException {}
final class Response extends \RuntimeException
{
    public function __construct(public array $body){parent::__construct();}
}
final class Http
{
    public static function fail(int $status,string $message):never{throw new HttpError($message,$status);}
    public static function json(array $body):never{throw new Response($body);}
}
final class Security
{
    public function company(array $user,mixed $company):int
    {
        if($user['role']!=='admin'&&$user['company_id']!==$company)Http::fail(403,'Account mismatch.');
        return $company;
    }
}
final class CustomerPermissions
{
    public function __construct(Database $db,int $company){}
    public function require(array $user,string $page):void
    {
        if($page!=='inventory'||($user['role']!=='admin'&&empty($user['grants']['view'])))Http::fail(403,'Missing grant.');
    }
    public function inventoryViewOnly(array $user):bool{return false;}
    public static function storeOperator(Database $db,array $user,int $company):bool{return !empty($user['operator']);}
    public function access(array $user,?string $through=null):array
    {
        return ['grants'=>['inventory'=>$user['grants']],'pages'=>['inventory'=>'shown']];
    }
}
final class InventoryStatusCoverage
{
    public static int $calls=0;
    public function __construct(Database $db){}
    public function homeConnected(int $company):array
    {
        if($company!==4)throw new \LogicException('Foreign channel lookup.');
        ++self::$calls;
        return ['n11'=>'n11','trendyol'=>'Trendyol','idefix'=>'idefix','pazarama'=>'Pazarama'];
    }
}
final class InventoryProductWorkspace
{
    public function __construct(Database $db){}
    public function read(int $company,string $key,array $user):array
    {
        if($company===4)throw new \LogicException('Legacy workspace used for Fiesta.');
        return ['legacy'=>$company,'key'=>$key];
    }
}

function check(bool $pass,string $message):void
{
    if(!$pass)throw new \RuntimeException($message);
    ++$GLOBALS['checks'];
}

function saveFile(string $file,string $data):void
{
    if(file_put_contents($file,$data,LOCK_EX)!==strlen($data))throw new \RuntimeException('Fixture write failed.');
}

function runTests(string $storage):void
{
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec("CREATE TABLE companies(id INTEGER,name TEXT);
        INSERT INTO companies VALUES(4,'FIESTA ANKASTRE'),(99,'CONTROL');
        CREATE TABLE website_projects(company_id INTEGER,project_key TEXT);
        CREATE TABLE application_preferences(preference_key TEXT);
        CREATE TABLE inventory_removed_products(company_id INTEGER,product_key TEXT);
        CREATE TABLE inventory_listings(company_id INTEGER,provider TEXT,product_key TEXT,listing_key TEXT,
            remote_id TEXT,sku TEXT,source_quantity INTEGER,evidence TEXT,observed_at TEXT);");
    $db->run('INSERT INTO website_projects VALUES(4,?)',[FiestaWebOrders::PROJECT]);
    $db->run('INSERT INTO application_preferences VALUES(?)',[hash('sha256','fiesta-parasut-native:v1')]);
    $key=hash('sha256','fiesta:parasut:13');
    $other=hash('sha256','fiesta:parasut:14');
    $old=hash('sha256','old');
    $card=['key'=>$key,'parasutId'=>'13','title'=>'Native product','sku'=>'P-13','barcode'=>'11113',
        'archived'=>false,'inWarehouse'=>true,'quantity'=>7,'available'=>7,'reasons'=>[],
        'master'=>['purchase'=>'private'],'levels'=>['1'=>7,'9'=>90],'depotTotal'=>97,'webKey'=>'private'];
    $second=['key'=>$other,'parasutId'=>'14','sku'=>'P-14','barcode'=>'11114']+$card;
    $snapshot=['time'=>time(),'warehouse'=>'1','company'=>4,'stats'=>['total'=>2],
        'rows'=>[$key=>$card,$other=>$second],'prices'=>[$key=>['purchaseCents'=>5195]]];
    $bridge=$storage.'/fiesta-parasut-bridge-v1.enc';
    $file=$storage.'/fiesta-parasut-inventory-v2.enc';
    saveFile($bridge,'offline');
    saveFile($storage.'/backup.key',random_bytes(32));
    $cipher=new DeliveryCipher($storage.'/backup.key');
    $save=static function(array $data)use($file,$cipher):void{
        saveFile($file,$cipher->seal(4,FiestaParasutInventory::SCOPE,$data));
    };
    $save($snapshot);
    $seed=static function(string $provider,string $sku,string $remote,array $extra=[],int $company=4)use($db,$key):void{
        $evidence=$extra+['identityVerified'=>true,'skuConfirmed'=>true,'sourceBarcode'=>'11113',
            'offerPriceCents'=>999999,'saleActive'=>true,'sourceTitle'=>'private'];
        $db->run('INSERT INTO inventory_listings VALUES(?,?,?,?,?,?,?,?,?)',[$company,$provider,$key,
            hash('sha256',$remote),$remote,$sku,257,json_encode($evidence,JSON_THROW_ON_ERROR),gmdate('c')]);
    };
    $seed('n11','P-13','address');
    $seed('n11','P-13','unrelated',[],99);
    $seed('Trendyol','P-13','11113',['catalogBarcode'=>'22222']);
    $seed('idefix','P-13','11113',['skuConfirmed'=>false]);
    $seed('Pazarama','P-13','11113',['deleted'=>true]);
    $seed('n11','P-14-BAD','same-barcode',['sourceBarcode'=>'11114']);
    $seed('n11','P-14','order-sku:P-14',['sourceBarcode'=>'11114']);
    $seed('Disconnected','P-13','hidden');
    $routes=new InventoryRoutes($db,new Security());
    $admin=['role'=>'admin','id'=>1];
    $client=['role'=>'client','id'=>2,'operator'=>true,'company_id'=>4,'grants'=>['view'=>true]];
    $get=static function(int $status=200,?string $id=null,?array $user=null,int $company=4,
        string $path='product',string $method='GET')use($db,$routes,$admin,$key):array{
        $_GET=['company'=>$company,'productKey'=>$id??$key];
        $before=$db->one('SELECT total_changes() n');
        try{
            $routes->handle('/api/inventory/'.$path,$method,$user??$admin);
            throw new \RuntimeException('No response.');
        }catch(HttpError $error){
            check($status===$error->getCode(),'Unexpected HTTP '.$error->getCode().' instead of '.$status.' for '.$path);
            return [];
        }catch(Response $response){
            check($status===200,'Unexpected success for '.$path);
            return $response->body;
        }finally{
            check($before===$db->one('SELECT total_changes() n'),'A read changed the database.');
        }
    };
    $answer=$get();
    $item=$answer['item'];
    foreach(['quantity','stockQuantity','storeQuantity','totalQuantity'] as $field)check($item[$field]===7,'Wrong '.$field);
    check($item['key']===$key&&$item['sku']==='P-13'&&$item['title']==='Native product','Wrong native card.');
    check($item['purchasePriceCents']===5195&&$item['marketplaceQuantity']===null,'Incorrect price or quantity source.');
    check($item['listedOn']===['n11']&&array_column($item['marketplaceIdentifiers'],'provider')===['n11'],'Invalid offer linked.');
    check($item['marketplaceStocks']===[['provider'=>'n11','sku'=>'P-13','quantity'=>null,'observedAt'=>null,
        'health'=>'unknown','saleActive'=>null]],'Historical offer leaked.');
    check(!str_contains(json_encode($item,JSON_THROW_ON_ERROR),'private')&&!isset($item['relatedMarketplaceStocks']),'Extra data leaked.');
    check(!$answer['marketplaceEditing']&&!$answer['marketplaceResults']&&$answer['settings']['mode']==='parasut','Legacy actions visible.');
    foreach(['editPurchasePrice','recordStoreSale','editStock'] as $action)check(!$answer['capabilities'][$action],'Write capability enabled.');
    check($get(id:$other)['item']['listedOn']===[],'Unlinked native card has a marketplace.');
    $calls=InventoryStatusCoverage::$calls;
    $restricted=$get(user:$client)['item'];
    foreach(['marketplaceStocks','marketplaceIdentifiers','purchasePriceCents','markets'] as $field)
        check(!array_key_exists($field,$restricted),'Restricted field '.$field);
    check($restricted['listedOn']===[]&&$calls===InventoryStatusCoverage::$calls,'Restricted channel lookup.');
    $client['grants']['viewMarketplaceStocks']=true;
    check($get(user:$client)['item']['listedOn']===['n11'],'Granted channel lookup missing.');
    $get(403,user:['operator'=>false]+$client);
    $get(403,user:['grants'=>[]]+$client);
    $get(403,user:$client,company:99);
    check($get(company:99)===['legacy'=>99,'key'=>$key],'Unmanaged store changed.');
    $get(404,id:$old);
    $get(400,id:'invalid');
    $get(404,path:'product-stock');
    foreach(['product-stock','matching','commands'] as $path)$get(409,path:$path,method:'POST');
    $seed('n11','P-13','second-address');
    check($get()['item']['listedOn']===[],'Duplicate offers linked.');
    foreach([['quantity'=>null],['quantity'=>'7'],['inWarehouse'=>false],['quantity'=>0]] as $changes){
        $copy=$snapshot;
        $copy['rows'][$key]=$changes+$card;
        $save($copy);
        check($get()['item']['quantity']===(($changes['quantity']??null)===0?0:null),'Ambiguous stock interpreted as zero.');
    }
    foreach([['sku'=>''],['sku'=>'p-14'],['key'=>$old],['parasutId'=>'99'],['archived'=>true]] as $changes){
        $copy=$snapshot;
        $copy['rows'][$key]=$changes+$card;
        $save($copy);
        $get(404);
    }
    foreach([['company'=>99],['time'=>time()-10000],['time'=>time()+600],['warehouse'=>''],['stats'=>['total'=>1]]] as $changes){
        $save($changes+$snapshot);
        $get(503);
    }
    $save($snapshot);
    $db->run('INSERT INTO inventory_removed_products VALUES(4,?)',[$key]);
    $get(404);
    $db->run('DELETE FROM inventory_removed_products');
    $db->run('DELETE FROM website_projects');
    $get(503);
    $db->run('INSERT INTO website_projects VALUES(4,?)',[FiestaWebOrders::PROJECT]);
    saveFile($file,'invalid snapshot');
    $get(503);
    if(!unlink($file))throw new \RuntimeException('Fixture removal failed.');
    $get(503);
    $save($snapshot);
    if(!unlink($bridge))throw new \RuntimeException('Bridge marker removal failed.');
    $get(503);
    check($get(company:99)['legacy']===99,'Lost Fiesta source affected a foreign company.');
}

$checks=0;
$locations=[dirname(__DIR__).'/src'];
if(!is_file($locations[0].'/InventoryRoutes.php')||!is_file(end($locations).'/FiestaParasutInventory.php'))
    throw new \InvalidArgumentException('Missing candidate InventoryRoutes.php or FiestaParasutInventory.php.');

$root=__DIR__.'/fixture-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new \RuntimeException('Cannot isolate fixture.');
try{
    $source=$root.'/src';
    $storage=$root.'/storage';
    if(!mkdir($source,0700)||!mkdir($storage,0700))throw new \RuntimeException('Fixture setup failed.');
    $stage=static function(string $class)use($locations,$source):string{
        if(!preg_match('/^[A-Za-z0-9_]+$/D',$class))throw new \LogicException('Unexpected class name.');
        $file='/'.$class.'.php';
        foreach($locations as $location){
            if(!is_file($location.$file))continue;
            if(!copy($location.$file,$source.$file))throw new \RuntimeException('Staging failed.');
            return $source.$file;
        }
        throw new \RuntimeException('Unknown dependency '.$class);
    };
    $stage('FiestaDepotCatalog');
    spl_autoload_register(static function(string $name)use($stage):void{
        if(str_starts_with($name,'Omnigo\\'))require_once $stage(substr($name,7));
    });
    runTests($storage);
    echo "PASS $checks checks, GET product and product-stock, isolated SQLite and synthetic storage.\n";
}finally{
    foreach([$source,$storage] as $directory){
        if(!is_dir($directory))continue;
        foreach(new \DirectoryIterator($directory) as $entry){
            if($entry->isFile()&&!unlink($entry->getPathname()))throw new \RuntimeException('Fixture cleanup failed.');
        }
        if(!rmdir($directory))throw new \RuntimeException('Directory cleanup failed.');
    }
    if(!rmdir($root))throw new \RuntimeException('Fixture cleanup failed.');
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{AccountSettingsSchema,Database,DeliveryCipher,IntegrationVault,InventoryCommonStock,IdefixStockGrant,MarketplaceProviderWrites,StockGatewayReceipt};

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountSettingsSchema::install($db);
InventoryCommonStock::install($db);
$db->run("INSERT INTO companies VALUES (7,'FIESTA ANKASTRE'),(8,'TERZİOĞLU SHOP'),(9,'VİZYONA')");
$path=tempnam(sys_get_temp_dir(),'grant-test-');
if($path===false)throw new RuntimeException();
try{
    if(file_put_contents($path,random_bytes(32))!==32)throw new RuntimeException();
    $cipher=new DeliveryCipher($path);
    $vault=new IntegrationVault($db,$path);
    $reader=new ReflectionMethod(IdefixStockGrant::class,'check');
    $check=fn(int $store):bool=>$reader->invoke(null,$db,$store,$path);
    $config=['vendorId'=>'5678','apiKey'=>'fixture','apiSecret'=>'fixture','enabled'=>true,'environment'=>'prod'];
    $grant=['companyId'=>7,'connectionVersion'=>1,'approved'=>true,'stageVerified'=>true,'scope'=>'inventory-upload',
        'clientFingerprint'=>hash('sha256','fixture'),'reference'=>'TEST-1','writer'=>'omnigo_only','expiresAt'=>time()+1800,
        'vendorId'=>'5678','stageBarcode'=>'SKU1','stageReceipt'=>StockGatewayReceipt::make('test-1','954','SKU1',3)];
    $save=static function(int $store,array $data)use($db,$cipher):void{
        $key='idefix-stock-grant:'.$store;
        $db->run('INSERT OR REPLACE INTO application_preferences VALUES(?,?,1,?)',[$key,$cipher->seal($store,$key.':1',$data),time()]);
    };
    foreach([7,8,9] as $store){
        $vault->save($store,$config,'idefix');
        $save($store,['companyId'=>$store]+$grant);
        if($check($store)!==($store!==9))throw new RuntimeException('Store ownership');
        if(MarketplaceProviderWrites::idefixApproved($db,$store))throw new RuntimeException('Price authority');
    }
    foreach([['approved'=>false],['revoked'=>true],['stageVerified'=>false],['scope'=>'price'],['writer'=>'unknown'],
        ['reference'=>''],['clientFingerprint'=>'wrong'],['vendorId'=>'4444'],['expiresAt'=>time()-1],
        ['companyId'=>8],['stageBarcode'=>'SKU2'],['connectionVersion'=>2]] as $change){
        $save(7,$change+$grant);
        if($check(7))throw new RuntimeException('Invalid grant accepted');
    }
    $save(7,$grant);
    $db->run("INSERT INTO records(company_id,kind,payload,version,updated) VALUES(7,'idefix_write_access','{}',1,?)",[gmdate('c')]);
    if($check(7))throw new RuntimeException('Competing decision');
    $vault->save(8,$config,'idefix');
    if($check(8))throw new RuntimeException('Changed version');
    $suffix=str_repeat('a',24).'-'.str_repeat('b',16);
    foreach(['pilot:idefix:init-'=>true,'pilot:idefix:sync-'=>true,'pilot:idefix:edit-'=>false,'pilot:n11:sync-'=>false] as $prefix=>$expected)
        if(IdefixStockGrant::automatic($prefix.$suffix)!==$expected)throw new RuntimeException('Request scope');
    echo "Idefix stock-only grant checks passed.\n";
}finally{
    unlink($path);
}

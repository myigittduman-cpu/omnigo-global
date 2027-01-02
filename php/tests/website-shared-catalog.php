<?php
declare(strict_types=1);
namespace Omnigo;

if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/bootstrap.php';

function assertSharedCatalog(bool $ok,string $message):void
{
    if(!$ok)throw new \RuntimeException($message);
}

try{
    $schema=file_get_contents(__DIR__.'/schema.sqlite.sql');
    if(!$schema)throw new \RuntimeException('Missing test schema');
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $db->pdo->exec($schema);
    $db->run("INSERT INTO companies(id,name) VALUES(4,'FIESTA ANKASTRE'),(20,'Birinci'),(21,'İkinci'),
        (22,'Omnigo test abcdef123456'),(23,'İnternet'),(24,'Karma'),(25,'Ortak'),(26,'Özel')");
    $read=static function(int $company)use($db):array{
        $db->pdo->exec('PRAGMA query_only=ON');
        try{
            $result=WebsiteSharedCatalog::read($db,$company);
            assertSharedCatalog(array_keys($result)===['current','checkedAt','rows']&&strtotime($result['checkedAt'])!==false,'Invalid response');
            if(!$result['current'])assertSharedCatalog($result['rows']===[],'Partial data on failure');
            return $result;
        }finally{$db->pdo->exec('PRAGMA query_only=OFF');}
    };
    assertSharedCatalog(!$read(20)['current'],'Missing inventory must not install itself');
    InventorySchema::install($db);
    $key=hash('sha256','same-key');
    $alias=hash('sha256','alias');
    $legacy=hash('sha256','order');
    $profiles=[
        20=>['workspacePolicy'=>['inventory'=>['mode'=>'store']],
            InventoryLiveSkuIdentity::POLICY=>['members'=>[$alias=>$key],'orderMembers'=>[$legacy=>$key]]],
        21=>['workspacePolicy'=>['inventory'=>['mode'=>'store']]],
        23=>['workspacePolicy'=>['inventory'=>['mode'=>'marketplace']]],
        24=>['workspacePolicy'=>['inventory'=>['mode'=>'both']]],
        25=>['workspacePolicy'=>['inventory'=>['mode'=>'horoz']]],
        26=>['stockSourceModel'=>'parasut']
    ];
    foreach($profiles as $id=>$profile)$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$id,json_encode($profile,JSON_THROW_ON_ERROR)]);
    foreach([0,-1,4,22,26,999] as $id)assertSharedCatalog(!$read($id)['current'],'Invalid or protected store');
    $empty=$read(20);
    assertSharedCatalog($empty['current']&&$empty['rows']===[],'Expected available empty inventory');
    $insert=static function(int $id,string $product,string $sku,string $title,mixed $qty,string $barcode='8691121035792')use($db):void{
        $db->run("INSERT INTO inventory_products(company_id,product_key,sku,title,barcode,quantity,image_url,updated)
            VALUES(?,?,?,?,?,?,'https://private.invalid',?)",[$id,$product,$sku,$title,$barcode,$qty,gmdate('c')]);
    };
    $insert(20,$key,' ST-1 ','Birinci ürün',7);
    $insert(21,$key,'ST-1','İkinci ürün',13);
    $insert(20,$alias,'ESKİ','Eski kod',40);
    $insert(20,$legacy,'KOD','Eski sipariş',41);
    $insert(20,'broken','BAD','Invalid key',10);
    $insert(20,hash('sha256','empty'),' ','Boş',15);
    $insert(20,hash('sha256','html'),'HTML','<script>bad()</script>',16);
    $removed=hash('sha256','removed');
    $insert(20,$removed,'DELETED','Silinmiş',3);
    $db->run('INSERT INTO inventory_removed_products(company_id,product_key,removed_at,actor_id) VALUES(?,?,?,1)',[20,$removed,gmdate('c')]);
    $db->run('INSERT INTO inventory_purchase_prices(company_id,product_key,amount_cents,actor_id,updated) VALUES(?,?,87543,1,?)',[20,$key,gmdate('c')]);
    $first=$read(20);
    assertSharedCatalog($first['current']&&$first['rows']===[[
        'key'=>$key,'sku'=>'ST-1','title'=>'Birinci ürün','barcode'=>'8691121035792','quantity'=>7,
        'priceCents'=>null,'archived'=>false,'review'=>false
    ]],'Store isolation, aliases, removal, price privacy or response allowlist');
    $other=$read(21)['rows'];
    assertSharedCatalog(count($other)===1&&$other[0]['title']==='İkinci ürün'&&$other[0]['quantity']===13,'Tenant key overlap');
    $db->run('UPDATE inventory_products SET quantity=0,title=? WHERE company_id=20 AND product_key=?',['Güncel ürün',$key]);
    $updated=$read(20)['rows'][0];
    assertSharedCatalog($updated['quantity']===0&&$updated['title']==='Güncel ürün'&&!$updated['review'],'Latest stock and zero preservation');
    $insert(20,InventoryLiveSkuIdentity::skuKey('st-1'),'st-1','Duplicate',3);
    $insert(20,hash('sha256','negative'),'NEG','Negative',-8);
    $insert(20,hash('sha256','fraction'),'DEC','Fraction',1.5);
    $insert(20,hash('sha256','unknown'),'UNKNOWN','Missing',null,'');
    $rows=$read(20)['rows'];
    assertSharedCatalog(in_array(InventoryLiveSkuIdentity::skuKey('ST-1'),array_column($rows,'key'),true),'Canonical stock code priority');
    assertSharedCatalog(count($rows)===4&&count(array_filter($rows,static fn(array $row):bool=>$row['quantity']===null&&$row['review']))===4,'Unverified inventory must not be guessed');
    $offer=static function(int $company,string $provider,int $quantity,int $age=0)use($db,$key):void{
        $db->run('INSERT INTO inventory_catalog_jobs(company_id,provider,last_success) VALUES(?,?,?)',[$company,strtolower($provider),gmdate('c')]);
        $db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at)
            VALUES(?,?,?,?,?,?,?,?,?)',[$company,$provider,$key,'private-id',$key,'ST-1',
                '{"saleActive":1,"identityVerified":true,"offerPriceCents":12345}', $quantity,gmdate('c',time()-$age)]);
    };
    foreach([23,24,25] as $id)$insert($id,$key,'ST-1','Ürün',2);
    $offer(23,'n11',8);
    $offer(24,'n11',3);
    $offer(25,'n11',9);
    $db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment) VALUES(25,?,2)',[$key]);
    foreach([23=>8,24=>5,25=>11] as $id=>$expected){
        $projected=$read($id);
        assertSharedCatalog($projected['current']&&count($projected['rows'])===1&&$projected['rows'][0]['quantity']===$expected
            &&$projected['rows'][0]['priceCents']===null&&!$projected['rows'][0]['review'],'Stock mode or offer leakage for '.$id);
    }
    $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=23',['{"identityVerified":false}']);
    $rejected=$read(23);
    assertSharedCatalog($rejected['current']&&count($rejected['rows'])===1&&$rejected['rows'][0]['quantity']===null,'Rejected offer identity');
    $db->run('UPDATE inventory_listings SET evidence=? WHERE company_id=23',['{"identityVerified":true}']);
    $offer(23,'Trendyol',9);
    $offer(24,'Trendyol',3,3600);
    foreach([23,24] as $id){
        $projected=$read($id);
        assertSharedCatalog($projected['current']&&count($projected['rows'])===1&&$projected['rows'][0]['quantity']===null
            &&$projected['rows'][0]['review'],'Stale or conflicting quantities');
    }
    $db->transaction(static function()use($db,$insert,$read):void{
        for($i=0;$i<405;$i++)$insert(25,hash('sha256','batch'.$i),'Batch-'.$i,'Ürün',null);
        $result=$read(25);
        assertSharedCatalog($db->pdo->inTransaction()&&$result['current']&&count($result['rows'])===406,'Batch or transaction ownership');
    });
    $db->run("UPDATE company_profiles SET payload='{' WHERE company_id=21");
    assertSharedCatalog(!$read(21)['current'],'Malformed store profile');
    $db->run('DROP TABLE inventory_removed_products');
    assertSharedCatalog(!$read(20)['current'],'Missing archive schema must fail closed');
    echo "Website shared catalog tests passed.\n";
}catch(\Throwable $error){
    fwrite(STDERR,$error->getMessage()."\n");
    exit(1);
}

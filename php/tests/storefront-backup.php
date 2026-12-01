<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,StorefrontSchema,StorefrontDesign,BackupArchive};
function fresh():Database{$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));StorefrontSchema::install($db);return $db;}
$db=fresh();$db->run("INSERT INTO companies VALUES(2,'TERZİOĞLU SHOP')");
$site=json_encode(StorefrontDesign::defaults('Terzioğlu Shop'),JSON_THROW_ON_ERROR);
$db->run('INSERT INTO storefront_sites VALUES(?,?,?,?)',[2,$site,4,gmdate('c')]);
$db->run('INSERT INTO storefront_media VALUES(?,?,?,?)',[2,str_repeat('c',64),json_encode(['mime'=>'image/webp','bytes'=>base64_encode('sentetik-gorsel'),'width'=>4,'height'=>4]),gmdate('c')]);
$db->run('INSERT INTO storefront_test_orders(company_id,request_id,request_hash,payload,created) VALUES(?,?,?,?,?)',[2,str_repeat('a',32),str_repeat('b',64),'{"status":"test","totalCents":12345,"paymentCollected":false,"stockChanged":false}',gmdate('c')]);
$key=random_bytes(32);$archive=BackupArchive::create($db,$key);$copy=fresh();BackupArchive::restore($copy,$archive,$key);
foreach(StorefrontSchema::TABLES as $table)if($db->all('SELECT * FROM '.$table)!==$copy->all('SELECT * FROM '.$table))throw new RuntimeException('Pilot yedekten eksik döndü: '.$table);
echo "Pilot taslağı ve deneme siparişleri şifreli yedeklemede korunuyor.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,WebsiteSchema,WebsiteModel,BackupArchive};
function websiteDatabase():Database{$db=new Database(['dsn'=>'sqlite::memory:']);$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));WebsiteSchema::install($db);return $db;}
$db=websiteDatabase();$db->run("INSERT INTO companies VALUES(2,'Örnek müşteri')");$site=WebsiteModel::blank();$site['brand']='Özel marka';$site['heroTitle']='Bağımsız site';$json=json_encode($site,JSON_THROW_ON_ERROR);$key=str_repeat('a',32);
$db->run('INSERT INTO website_projects(project_key,company_id,payload,published_payload,published_version,domain_token,created,updated) VALUES(?,?,?,?,?,?,?,?)',[$key,2,$json,$json,1,str_repeat('c',48),gmdate('c'),gmdate('c')]);
$db->run('INSERT INTO website_media VALUES(?,?,?,?)',[$key,str_repeat('b',64),'{}',gmdate('c')]);
$secret=random_bytes(32);$archive=BackupArchive::create($db,$secret);$copy=websiteDatabase();BackupArchive::restore($copy,$archive,$secret);
foreach(WebsiteSchema::TABLES as $table)if($db->all('SELECT * FROM '.$table)!==$copy->all('SELECT * FROM '.$table))throw new RuntimeException('Site yedekten eksik döndü.');
echo "Bağımsız taslak, yayın sürümü ve görseller şifreli yedekten aynı döndü.\n";

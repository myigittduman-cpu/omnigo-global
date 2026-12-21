<?php
declare(strict_types=1);
require dirname(__DIR__).'/bin/install-stock-guards.php';
use Omnigo\{AccountSettingsSchema,CustomerPermissions,Database,MarketplaceStockSchema};

function check(bool $condition):void{
    if(!$condition)throw new RuntimeException('Stok koruması testi başarısız.');
}
function blocked(Database $db):void{
    $before=$db->all('SELECT * FROM application_preferences');
    try{StockGuardInstaller::run($db,true);}
    catch(DomainException){check($before===$db->all('SELECT * FROM application_preferences'));return;}
    throw new RuntimeException('Belirsiz mağaza kabul edildi.');
}
$db=new Database(['dsn'=>'sqlite::memory:']);
AccountSettingsSchema::install($db);
$db->run('CREATE TABLE companies(id INTEGER PRIMARY KEY,name TEXT NOT NULL)');
$db->run('CREATE TABLE marketplace_stock_requests(company_id INTEGER,lease_until INTEGER)');
$db->run("INSERT INTO companies VALUES(7,'Test')");
blocked($db);
$db->run("INSERT INTO companies VALUES(8,'VİZYONA'),(9,'Vizyona Beyaz Eşya')");
blocked($db);
$db->run("UPDATE companies SET name='Başka' WHERE id=9");
$initial=$db->all("SELECT * FROM application_preferences");
StockGuardInstaller::run($db,false);
check(!MarketplaceStockSchema::hasSubmissionTiming($db)&&$initial===$db->all('SELECT * FROM application_preferences'));
StockGuardInstaller::run($db,true);
check(!MarketplaceStockSchema::hasSubmissionTiming($db));
check(CustomerPermissions::usesEntegra($db,8,'Renamed'));
StockGuardInstaller::run($db,true,true);
check(MarketplaceStockSchema::hasSubmissionTiming($db));
check(array_column($db->all('PRAGMA index_info(marketplace_stock_lease)'),'name')===['company_id','lease_until']);
check($db->one('SELECT preference_key FROM application_preferences WHERE preference_key LIKE \'stock%\'')['preference_key']==='stock_owner:entegra:8');
$db->run("UPDATE application_preferences SET version=5,updated=123,preference_value='kept' WHERE preference_key='stock_owner:entegra:8'");
$before=$db->all('SELECT * FROM application_preferences');
StockGuardInstaller::run($db,true);
$db->run("UPDATE companies SET name='Yeni' WHERE id=8");
StockGuardInstaller::run($db,true);
check(CustomerPermissions::usesEntegra($db,8,'Yeni')&&$before===$db->all('SELECT * FROM application_preferences'));
$db->run("UPDATE companies SET name='Vizyona' WHERE id=7");
blocked($db);
$db->run("INSERT INTO application_preferences VALUES('stock_owner:entegra:7','1',1,1)");
blocked($db);
echo "OK\n";

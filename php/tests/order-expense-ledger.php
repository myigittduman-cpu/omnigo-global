<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{Database,DeliveryCipher,AccountSettingsSchema,ProfitabilitySchema,OrderExpenseLedger,HttpError};
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
AccountSettingsSchema::install($db);
ProfitabilitySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'First'),(2,'Second')");
$db->run("INSERT INTO profitability_orders VALUES(1,'trendyol','abc','123',100),(2,'trendyol','abc','123',100)");
$ledger=new OrderExpenseLedger($db,DeliveryCipher::withKey(random_bytes(32)));
$admin=['id'=>1,'role'=>'admin'];
$input=['date'=>'2026-12-01','kind'=>'cancel','document'=>'INV-01','amount'=>30000,'provider'=>'trendyol','id'=>'abc','version'=>0];
$ledger->save($admin,1,$input);
foreach([[$admin,$input,409],[$admin,[...$input,'version'=>1],409],[['role'=>'client'],$input,403]] as [$user,$body,$code]){
    try{$ledger->save($user,1,$body);throw new RuntimeException('Unsafe write');}
    catch(HttpError $e){if($e->getCode()!==$code)throw $e;}
}
$ledger->save($admin,1,[...$input,'document'=>'CR-01','amount'=>-3000,'version'=>1]);
foreach([1,2] as $company){
    $read=$ledger->report($company,'company_id=?',[$company],[['provider'=>'trendyol','external_id'=>'abc']],false);
    if($read['summary']['cancel']!==($company===1?27000:0)||isset($read['details'][0][0]['doc']))throw new RuntimeException('Incorrect amount or exposure');
}
echo 'Order expenses OK'.PHP_EOL;

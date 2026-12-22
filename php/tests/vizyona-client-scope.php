<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerAccountRoles,CustomerPermissions,CustomerPermissionCatalog,CustomerTurnoverDisplay,Database,InventorySchema,InventoryPermissionPolicy};

function verify(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(5,'Other')");
$full=[];
foreach(CustomerPermissionCatalog::pages() as $page=>$definition)$full[$page]=array_fill_keys($definition['actions'],true);
$roles=[11=>CustomerAccountRoles::MANAGER,12=>CustomerAccountRoles::LOGISTICS,13=>CustomerAccountRoles::STORE_ADMIN];
$hidden=$full;
$hidden['inventory']['view']=false;
$profile=['workspacePolicy'=>['pages'=>['inventory'=>'shown'],'roles'=>$roles,'users'=>[11=>$full,12=>$hidden,13=>$full]]];
foreach([1,5] as $company)$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[$company,json_encode($profile,JSON_THROW_ON_ERROR)]);
$policy=new CustomerPermissions($db,1);
foreach([11,12,13,14] as $id){
    $client=['id'=>$id,'role'=>'client','company_id'=>1];
    foreach(['2024-01-01','2026-11-30','2026-12-01','2027-01-01'] as $through){
        $access=$policy->access($client,$through);
        verify($access['vizyonaClient']&&$policy->protectsLifecycle($client,$through),'All periods');
        foreach(['inbox','financeProfitability','returns'] as $page)verify($access['pages'][$page]==='hidden'&&empty($access['grants'][$page]['view']),$page);
        foreach(array_intersect_key($access['grants'],array_flip(['overview','overviewSales','overviewTop','analytics','reports'])) as $actions)foreach(['viewCancelledRecords','viewReturnedRecords','viewAfterCancellationTurnover'] as $flag)verify(empty($actions[$flag]),$flag);
        verify(CustomerTurnoverDisplay::canView($access)===($id!==12),'Existing turnover permission');
    }
    $caps=InventoryPermissionPolicy::capabilities($policy,$client);
    verify($caps['view']&&$policy->inventoryViewOnly($client),'Read only');
    foreach(['editStock','editPurchasePrice','recordStoreSale'] as $action)verify(!$caps[$action],$action);
    if($id===12)verify(!$caps['viewSales']&&!$caps['viewMarketplaceStocks'],'No dormant inventory grants');
    if($id===11)verify($caps['viewSales'],'Preserve regular stock sales');
}
$admin=['role'=>'admin','id'=>99];
$other=new CustomerPermissions($db,5);
$client=['role'=>'client','id'=>11,'company_id'=>5];
foreach([[$policy,$admin],[$other,$client]] as [$scope,$actor]){
    verify(!$scope->protectsLifecycle($actor)&&!$scope->inventoryViewOnly($actor),'Scope isolation');
    verify(!isset($scope->access($actor)['vizyonaClient']),'Other accounts unchanged');
}
$today=['available'=>true,'salesOrders'=>2,'orders'=>3,'salesTurnoverCents'=>800,'grossCents'=>1000,'returnCents'=>100,'cancelCents'=>200];
foreach([true,false] as $money){
    verify(Omnigo\CustomerDashboardAccess::homeDay([],$money,'2026-11-30')['date']==='2026-11-30','Snapshot date');
    $day=Omnigo\CustomerDashboardAccess::homeDay([['channel'=>'A','periods'=>['today'=>$today]]],$money);
    verify($day['channels']===[['channel'=>'A','orders'=>2]+($money?['turnoverCents'=>800]:[])],'Daily safe totals');
}
echo "Vizyona client scope passed.\n";

<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
use Omnigo\{CustomerPermissions,Database,InventorySchema};

function verify(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
InventorySchema::install($db);
$db->run("INSERT INTO companies VALUES(1,'VİZYONA'),(2,'Example A'),(4,'Example B'),(5,'Other')");
$grants=['orders'=>['view'=>false,'upload'=>true],'shipments'=>['view'=>true,'status'=>true],
    'inventory'=>['view'=>false,'editStock'=>true],'analytics'=>['view'=>false,'export'=>true]];
$profile=['workspacePolicy'=>['users'=>['9'=>$grants]]];
$admin=['id'=>8,'role'=>'admin'];
foreach([2=>'TERZİOĞLU SHOP',4=>'FIESTA ANKASTRE'] as $id=>$name){
    $user=['id'=>9,'role'=>'client','company_id'=>$id];
    $db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(?,?,1)',[$id,json_encode($profile,JSON_THROW_ON_ERROR)]);
    $original=new CustomerPermissions($db,$id);
    $before=$original->access($user);
    $db->run('UPDATE companies SET name=? WHERE id=?',[$name,$id]);
    $policy=new CustomerPermissions($db,$id);
    $after=$policy->access($user);
    verify(CustomerPermissions::storeOverview($db,$user,$id)&&$after['storeOverview']&&$after['overviewLayout']==='tabs','Store view');
    verify(!CustomerPermissions::storeOverview($db,$admin,$id)&&!isset($policy->access($admin)['storeOverview']),'Admin unaffected');
    verify(!CustomerPermissions::storeOverview($db,$user,6-$id),'Tenant boundary');
    verify(Omnigo\InboxReplyPolicy::storeAccess($db,$user,$id),'Own store inline reply');
    verify(!Omnigo\InboxReplyPolicy::storeAccess($db,$user,6-$id),'Deny another store reply');
    foreach(['overview','overviewSales','overviewTop','fileCenter','orders','inbox','returns','inventory','shipments','analytics','financeProfitability','payments','support','connections'] as $page){
        verify($after['pages'][$page]==='shown'&&$after['grants'][$page]['view'],$page);
    }
    verify(!$policy->allows($user,'visibility')&&!$policy->allows($user,'inbox','reply'),'No management or reply access');
    verify($policy->allows($user,'shipments','status'),'Preserve existing action');
    foreach($after['grants'] as $page=>$actions)foreach($actions as $action=>$enabled){
        if(str_starts_with($action,'view'))continue;
        $prior=$before['grants'][$page]??[];
        verify((!empty($actions['view'])&&$enabled)===(!empty($prior['view'])&&!empty($prior[$action])),"Unexpected action change $page.$action");
    }
}
foreach([2,4] as $id){
    $user=['id'=>9,'role'=>'client','company_id'=>$id];
    $all=\Omnigo\CustomerPermissionCatalog::pages()['inventory']['actions'];
    $template=['storeAccessTemplate'=>true,'workspacePolicy'=>['inventory'=>['mode'=>'horoz'],'pages'=>['inventory'=>'shown'],
        'users'=>[9=>['inventory'=>array_fill_keys($all,true),'orders'=>['view'=>false]]]]];
    $set=fn($value)=>$db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',[json_encode($value,JSON_THROW_ON_ERROR),$id]);
    $set($template);
    verify(CustomerPermissions::storeOperator($db,$user,$id),'Store operator');
    verify(!(new CustomerPermissions($db,$id))->allows($user,'orders'),'Personal revocation');
    verify(!CustomerPermissions::storeOperator($db,$user,6-$id),'No other company');
    $template['workspacePolicy']['users'][9]['inventory']['editStock']=false;
    $set($template);
    verify(!CustomerPermissions::storeOperator($db,$user,$id),'No operator after revocation');
}
foreach([1,5] as $id){
    verify(!Omnigo\InboxReplyPolicy::storeAccess($db,['id'=>9,'role'=>'client','company_id'=>$id],$id),'Keep other stores out');
    $user=['id'=>9,'role'=>'client','company_id'=>$id];
    verify(!isset((new CustomerPermissions($db,$id))->access($user)['storeOverview']),'Other stores unaffected');
}
$db->run("INSERT INTO application_preferences VALUES('stock_owner:entegra:4','1',1,0)");
verify(!CustomerPermissions::storeOverview($db,['id'=>9,'role'=>'client','company_id'=>4],4),'Inbound-only store excluded');
echo "Store overview policy passed.\n";

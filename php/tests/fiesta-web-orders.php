<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';

use Omnigo\{CustomerAccountRoles,Database,DeliveryCipher,DeliverySchema,FiestaWebOrders,HttpError,ManagementSchema,
    OrderDetails,OrderList,RecentOrderSchema,ReportingRoutes,Security,ShipmentSchema,WebsiteCommonOrders,WebsiteSchema};

function checkFiestaWeb(bool $ok,string $reason):void
{
    if(!$ok)throw new RuntimeException($reason);
}
function rejectFiestaWeb(callable $action,int $status):void
{
    try{$action();}catch(HttpError $error){
        checkFiestaWeb($status===$error->getCode(),'Unexpected rejection '.$error->getCode());
        return;
    }
    throw new RuntimeException('Expected HTTP '.$status);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
DeliverySchema::install($db);
ShipmentSchema::install($db);
ManagementSchema::install($db);
RecentOrderSchema::install($db);
WebsiteSchema::install($db);
$db->run("INSERT INTO companies VALUES(2,'Other'),(4,'FIESTA ANKASTRE')");
$grants=['orders'=>['view'=>true,'viewCancelledRecords'=>false,'viewReturnedRecords'=>false]];
$profile=['storeAccessTemplate'=>true,'workspacePolicy'=>['pages'=>['orders'=>'shown'],
    'users'=>[11=>$grants,12=>$grants,13=>['orders'=>['view'=>false]]],
    'roles'=>[11=>CustomerAccountRoles::MANAGER,12=>CustomerAccountRoles::LOGISTICS,13=>CustomerAccountRoles::MANAGER]]];
$db->run('INSERT INTO company_profiles(company_id,payload,version) VALUES(4,?,1)',[json_encode($profile,JSON_THROW_ON_ERROR)]);
$admin=['id'=>1,'role'=>'admin'];
$client=['id'=>11,'role'=>'client','company_id'=>4];
$logistics=['id'=>12]+$client;
$denied=['id'=>13]+$client;
$site=FiestaWebOrders::PROJECT;
$other=str_repeat('a',32);
$inactive=str_repeat('b',32);
putenv('OMNIGO_WEBSITE_STOCK_PROJECTS='.$other);
$cipher=DeliveryCipher::withKey(random_bytes(32));
$web=new FiestaWebOrders($db,$cipher);
$details=new OrderDetails($db,$cipher);
$orders=new OrderList($db,$details);
$route=new ReportingRoutes($db,new Security($db,[]));
$_GET=['company'=>'4','view'=>'summary'];
rejectFiestaWeb(fn()=>$route->handle('/api/fiesta-web/orders','POST',$admin),405);
rejectFiestaWeb(fn()=>$route->handle('/api/fiesta-web/orders','GET',['company_id'=>2]+$client),403);
rejectFiestaWeb(fn()=>$web->report($admin,4,'summary'),404);
rejectFiestaWeb(fn()=>$web->report($admin,2,'summary'),404);
rejectFiestaWeb(fn()=>$web->report($denied,4,'history'),403);
rejectFiestaWeb(fn()=>$web->report($client,4,'unknown'),400);

foreach([$site,$other,$inactive] as $key){
    $db->run('INSERT INTO website_projects(project_key,company_id,payload,domain_token,created,updated) VALUES(?,4,?,?,?,?)',
        [$key,'{}',str_repeat('d',48),gmdate('c'),gmdate('c')]);
}
$empty=$web->report($client,4,'summary');
checkFiestaWeb($empty['configured']&&$empty['sourceState']==='ready'&&$empty['checkedAt']>0
    &&$empty['count']===0&&$empty['monthTotalCents']===0&&$web->report($client,4,'history')['rows']===[],'Empty active project');
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
$start=$today->modify('first day of this month');
$add=static function(string $project,int $n,string $state,int $amount,DateTimeImmutable $time)use($db,$cipher):string{
    $key=str_pad((string)$n,24,'0',STR_PAD_LEFT);
    $date=gmdate('c',$time->getTimestamp());
    $snapshot=['buyer'=>['name'=>'Fixture Person','phone'=>'00000999','email'=>'private@example.invalid',
        'city'=>'Ankara','district'=>'Test','address'=>'Fixture address'],'transfer'=>['iban'=>'private'],
        'lines'=>[['sku'=>'SKU-'.$n,'title'=>'Product '.$n,'quantity'=>1,'unitCents'=>$amount]]];
    $db->run('INSERT INTO website_orders(project_key,order_key,request_id,request_hash,method,status,total_cents,payload,created,updated)
        VALUES(?,?,?,?,?,?,?,?,?,?)',[$project,$key,str_repeat('c',8).$key,str_repeat('0',64),'bankTransfer',$state,
            $amount,$cipher->seal(4,$project.':'.$key,$snapshot),$date,$date]);
    return 'web-'.$project.'-'.$key;
};
$id=$add($site,1,'paid',1200,$today);
$add($site,2,'paid',300,$start);
$add($site,3,'paid',500,$start->modify('-1 second'));
$cancelled=$add($site,4,'cancelled',250,$today);
$add($site,5,'returned',300,$today);
$add($site,6,'awaiting_transfer',1400,$today);
$add($site,7,'due_on_delivery',500,$today);
$add($other,8,'paid',9000,$today);
$add($inactive,9,'paid',18000,$today);
$market=['externalId'=>'M-1','orders'=>1,'createdAt'=>gmdate('c',$today->getTimestamp()),'grossCents'=>670];
$db->run("INSERT INTO records(company_id,kind,payload,updated) VALUES(4,'order_n11',?,?)",[json_encode($market,JSON_THROW_ON_ERROR),gmdate('c')]);
$before=$db->one('SELECT total_changes() AS n');
$summary=$web->report($admin,4,'summary');
checkFiestaWeb($summary['count']===($today==$start?2:1)&&$summary['totalCents']===($today==$start?1500:1200)
    &&$summary['monthCount']===2&&$summary['monthTotalCents']===1500,'Only paid orders within Istanbul calendar bounds');
$hidden=$web->report($logistics,4,'summary');
checkFiestaWeb($hidden['count']===$summary['count']&&$hidden['totalCents']===null&&$hidden['monthTotalCents']===null,'Summary masking');
$history=$web->report($admin,4,'history')['rows'];
checkFiestaWeb(count($history)===7&&array_count_values(array_column($history,'status'))===
    ['pending'=>2,'returned'=>1,'cancelled'=>1,'completed'=>3],'Status mapping and project isolation');
checkFiestaWeb(!preg_match('/Fixture|private|00000999|address|city|transfer|unitCents|buyer|contact|payload|externalId/i',
    json_encode($history,JSON_THROW_ON_ERROR)),'History excludes personal data and product prices');
$restricted=$web->report($logistics,4,'history')['rows'];
checkFiestaWeb(count($restricted)===5&&array_unique(array_column($restricted,'totalCents'))===[null],'History follows table and amount permissions');
$scope=['from'=>$start->modify('-1 day')->format('Y-m-d'),'to'=>$today->format('Y-m-d')];
$filter=$scope+['provider'=>'website'];
$all=$orders->listing($admin,4,$scope,true);
checkFiestaWeb($all['total']===9&&array_count_values(array_column($all['items'],'provider'))['Web sitesi']===1,'Other active site stays generic');
$selected=$orders->listing($admin,4,$filter,true);
checkFiestaWeb($selected['total']===7&&$selected['directProviders']->website==='Fiesta Web'
    &&array_unique(array_column($selected['items'],'provider'))===['Fiesta Web']
    &&count(array_filter($selected['items'],static fn(array $row)=>$row['readOnly']===true))===7,'One read-only Fiesta row per order');
$search=$orders->listing($admin,4,$filter+['query'=>'SKU-1','province'=>'Ankara'],true);
checkFiestaWeb($search['total']===1&&$search['items'][0]['id']===$id&&$search['items'][0]['destinations'][0]['email']==='private@example.invalid','Admin search');
checkFiestaWeb($orders->listing($client,4,$filter+['status'=>'pending'])['total']===2,'Pending statuses');
$restrictedList=$orders->listing($logistics,4,$filter);
checkFiestaWeb($restrictedList['total']===5&&!preg_match('/grossCents|unitCents|destinations|private/',json_encode($restrictedList['items'],JSON_THROW_ON_ERROR)),'List masking');
$one=$details->detail($logistics,4,$id);
checkFiestaWeb($one['readOnly']&&$one['provider']==='Fiesta Web'&&!isset($one['grossCents'])&&!isset($one['products'][0]['unitCents']),'Detail masking');
rejectFiestaWeb(fn()=>$details->detail($client,4,$cancelled),403);
rejectFiestaWeb(fn()=>$details->detail($admin,2,$id),404);
checkFiestaWeb($orders->listing($admin,2,$filter)['total']===0,'No cross-company orders');
checkFiestaWeb($orders->dailyMarketplaceOrders($admin,4,$scope['to'])['channels']===[['channel'=>'n11','orders'=>1,'grossCents'=>670]],'No double counting in marketplace totals');
putenv('OMNIGO_WEBSITE_STOCK_PROJECTS='.$other.','.$site);
checkFiestaWeb(count(WebsiteCommonOrders::projects($db,4))===2&&$orders->listing($admin,4,$filter)['total']===7,'Stock-linked project included once');
checkFiestaWeb($before===$db->one('SELECT total_changes() AS n')&&!$db->all('SELECT * FROM delivery_orders'),'No writes or fulfillment');
echo "Fiesta Web combined orders OK\n";

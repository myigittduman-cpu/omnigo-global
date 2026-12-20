<?php
declare(strict_types=1);
require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';
use Omnigo\{Database,DirectMarketplaceSyncAdapter,HttpError,OrderList,PaymentCalendar,ReportingService,Repository,ReturnRequestList,SalesAnalytics};

function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
$repo=new Repository($db);
$excluded=$repo->createCompany('Vizyona');
$company=$repo->createCompany('Fixture',['n11']);
$other=$repo->createCompany('Other',['n11']);
$admin=dashboardTestActor($db,'admin');
$client=dashboardTestActor($db,'client',$company);
$day=(new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
$month=substr($day,0,7);
$range=['from'=>$day,'to'=>$day];
$write=static function(string $kind,array $row)use($company,$db):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,json_encode($row,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$state=static function(string $type,array $row)use($company,$db):void{
    $db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[
        DirectMarketplaceSyncAdapter::stateKey($company,'shopify',$type),json_encode($row,JSON_THROW_ON_ERROR),time()]);
};
$state('orders',['salesFrom'=>strtotime($day.' -5 days'),'lastThrough'=>time()]);
$sale=['grossCents'=>57300,'cancelCents'=>0,'returnCents'=>0];
$order=['externalId'=>'fixture','orders'=>1,'state'=>'FULFILLED','createdAt'=>$day.'T12:00:00+03:00',...$sale];
foreach([$company,$other] as $tenant){
    $db->run("INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,'shopify',?,?,?)",[
        $tenant,'fixture',json_encode([...$order,'shopifyTest'=>false,'shopifySale'=>$sale],JSON_THROW_ON_ERROR),gmdate('c')]);
}
$write('order_n11',[...$order,'externalId'=>'regular']);
foreach(['n11'=>400,'Shopify'=>700] as $name=>$amount){
    $write('payments',['channel'=>$name,'status'=>'pending','expectedDate'=>$day,'paidDate'=>'','expectedCents'=>$amount,'actualCents'=>0]);
}
$before=$db->all('SELECT * FROM records ORDER BY id');
$orders=new OrderList($db);
try{$orders->listing($client,$company,['provider'=>'shopify',...$range]);throw new RuntimeException('Missing order grant was bypassed');}
catch(HttpError $e){check($e->getCode()===403,'Order grant is preserved');}
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode([
    'workspacePolicy'=>['defaults'=>['orders'=>['view'=>true],'overview'=>['view'=>true],'overviewSales'=>['view'=>true]]],
],JSON_THROW_ON_ERROR)]);
foreach([$admin,$client] as $user){
    $common=$orders->listing($user,$company,$range);
    check($common['total']===1&&array_column($common['items'],'provider')===['n11'],'General orders exclude direct Shopify receipts before counting');
    check(!isset($common['directProviders']->shopify)&&!in_array('Shopify',array_column($common['sync'],'provider'),true),'General order options exclude Shopify');
    $normal=$repo->dashboard($user,$company,$month,$range);
    check(!in_array('Shopify',array_column($normal['marketplaceSales']['channels'],'channel'),true),'General sales exclude Shopify');
    if($user['role']==='admin'){
        $shop=$orders->listing($user,$company,['provider'=>'shopify',...$range]);
        check($shop['total']===1&&array_column($shop['items'],'provider')===['Shopify'],'Scoped orders use only the selected store');
        check((array)$shop['directProviders']===['shopify'=>'Shopify']&&array_column($shop['sync'],'provider')===['Shopify'],'Scoped filters and sync state');
        $dedicated=$repo->dashboard($user,$company,$month,$range,shopify:true);
        check(array_column($dedicated['marketplaceSales']['channels'],'channel')===['Shopify'],'Historical Shopify receipts remain accessible after disconnect');
        check($normal['summary']['expectedCents']===400&&$dedicated['summary']['expectedCents']===700,'Separate dashboard payout totals');
        check($dedicated['summary']['grossCents']===57300&&$normal['summary']['grossCents']===0,'Separate dashboard sales totals');
    }else check(!$normal['shopifyAvailable'],'Disconnected stores do not expose a customer shortcut');
}
$payments=new PaymentCalendar($db);
$normal=$payments->report($admin,$company,$day,$day,'all',true);
$shop=$payments->report($admin,$company,$day,$day,'Shopify',true);
check($normal['marketplaces']===['n11']&&$shop['marketplaces']===['Shopify'],'Scoped payment filters');
check($normal['summary']['estimatedCents']===400&&$shop['summary']['estimatedCents']===700,'Scoped payment calendar totals');
check(!in_array('Shopify',$normal['upcoming']['manualChannels'],true)&&!in_array('n11',$shop['upcoming']['manualChannels'],true),'Scoped payout actions');
$analytics=new ReportingService($db);
check(array_column($analytics->report($admin,$company,$day,$day)['series'],'channel')===['n11'],'General analytics excludes Shopify');
$report=$analytics->report($admin,$company,$day,$day,'Shopify');
check(array_column($report['series'],'channel')===['Shopify']&&$report['totals']['grossCents']===57300,'Dedicated analytics reports only Shopify sales');
check($before===$db->all('SELECT * FROM records ORDER BY id'),'Viewing reports does not change historical records');
$returns=new ReturnRequestList($db);
foreach([
    fn()=>$repo->dashboard($client,$company,$month,shopify:true),
    fn()=>$orders->listing($client,$company,['provider'=>'shopify',...$range]),
    fn()=>$payments->report($client,$company,$day,$day,'Shopify'),
    fn()=>$repo->dashboard($admin,$excluded,$month,shopify:true),
    fn()=>$orders->listing($admin,$excluded,['provider'=>'shopify',...$range]),
    fn()=>$returns->listing($admin,$excluded,['provider'=>'shopify']),
    fn()=>$payments->report($admin,$excluded,$day,$day,'Shopify'),
    fn()=>(new SalesAnalytics($db))->report($admin,$excluded,'Shopify',$day,$day),
] as $read){
    try{$read();throw new RuntimeException('Store restriction was bypassed');}
    catch(HttpError $e){check($e->getCode()===404,'Store scope error');}
}
$payment=$shop['items'][0];
$approved=(new \Omnigo\UpcomingPaymentReceipt($db))->approve([...$admin,'name'=>'Operator'],$company,[
    'id'=>$payment['id'],'version'=>$payment['version'],'paidDate'=>$day,'actualCents'=>700,
]);
check($approved['channel']==='Shopify'&&$approved['status']==='paid','A receipt uses its own calendar scope');
check($payments->report($admin,$company,$day,$day)['summary']['receivedCents']===0,'A Shopify receipt is not added to the shared view');
$write('integration_shopify',[]);
$state('requests',['connectionVersion'=>1,'lastCompletedAt'=>gmdate('c'),'requests'=>['from'=>$day,'through'=>$day,'items'=>[
    ['id'=>'return-1','orderNumber'=>'fixture','kind'=>'return','status'=>'REQUESTED','date'=>$day],
]]]);
check($returns->listing($admin,$company,[])['total']===0&&$returns->pendingCount($company)===0,'Normal returns and badge exclude Shopify');
check($returns->listing($admin,$company,['provider'=>'shopify'])['total']===1,'Dedicated returns include Shopify');
// Listing and bulk removal use the same owner + company + channel predicate.
\Omnigo\FileCenterSchema::install($db);
$owner=(int)$admin['id'];
$addFile=static function(string $name,string $category,int $actor)use($db,$company):int{
    $db->run('INSERT INTO file_center_archives(company_id,owner_id,file_key,payload,updated) VALUES(?,?,?,?,?)',
        [$company,$actor,hash('sha256',$name),json_encode(compact('name','category'),JSON_THROW_ON_ERROR),gmdate('c')]);
    return $db->insertId();
};
$ordinary=$addFile('products.xlsx','stock',$owner);
$old=$addFile('sales-Shopify.xlsx','finance',$owner);
$new=$addFile('finance.pdf','shopify',$owner);
$addFile('private.pdf','shopify',$owner+1);
$cipher=new \Omnigo\DeliveryCipher('unused');
$sharedArchive=new \Omnigo\FileCenterArchive($db,$cipher,'unused');
$shopArchive=new \Omnigo\FileCenterArchive($db,$cipher,'unused',true);
check(array_column($sharedArchive->listing($company,$owner,0)['items'],'id')===[$ordinary],'General archive excludes Shopify files');
check(array_column($shopArchive->listing($company,$owner,0)['items'],'id')===[$new,$old],'Dedicated archive includes old and new Shopify files');
check($shopArchive->remove($company,$owner,[$ordinary,$new])===1,'Removal cannot affect files from another scope');
check($sharedArchive->listing($company,$owner,0)['total']===1,'General archive remains intact');
echo "Shopify page scope, access, order counts, returns, sales and payouts OK.\n";

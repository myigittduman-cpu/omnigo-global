<?php
declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/fixtures/dashboard-context.php';

use Omnigo\{AssistantSales,CustomerAccountRoles,Database,ProfitabilitySchema,ReportPeriod,Repository,Validation};

function check(bool $ok,string $message):void
{
    if(!$ok)throw new RuntimeException($message);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
prepareDashboardTestSchema($db);
ProfitabilitySchema::install($db);
$repo=new Repository($db);
$company=$repo->createCompany('Vizyona');
$other=$repo->createCompany('Diğer mağaza');
$client=dashboardTestActor($db,'client',$company);
$admin=dashboardTestActor($db,'admin');
$service=new AssistantSales($db);
$today=new DateTimeImmutable('today',new DateTimeZone('Europe/Istanbul'));
$date=$today->format('Y-m-d');
[$previous]=ReportPeriod::previous($date,$date);
$save=static function(int $company,string $kind,array $payload)use($db):void{
    $db->run('INSERT INTO records(company_id,kind,payload,updated) VALUES(?,?,?,?)',[$company,$kind,json_encode($payload,JSON_THROW_ON_ERROR),gmdate('c')]);
};
$save($company,'sync_koctas',['startDate'=>$today->modify('-100 days')->format(DATE_ATOM),'watermark'=>gmdate('c'),
    'returnRequests'=>['items'=>[['id'=>'claim','orderNumber'=>'demo','lineId'=>'sample','claimId'=>'claim','status'=>'CLOSED','quantity'=>1]]]]);
foreach([[$company,$date,25000,5000],[$company,$previous,40000,0],[$other,$date,999999,0]] as [$store,$day,$gross,$cancel]){
    // Use a settled return for the deduction. An unattributed cancellation must not reduce projected sales.
    $returned=$day>=Omnigo\SalesPolicy::START?$cancel:0;
    if($returned>0)$cancel=1000;
    $save($store,'order_koctas',['externalId'=>'demo','createdAt'=>$day.'T00:00:00+03:00','orders'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returned,
        'products'=>[['lineId'=>'sample','sku'=>'private','title'=>'private','quantity'=>3,'netQuantity'=>1,'cancelledQuantity'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>$returned,'netCents'=>$gross-$cancel-$returned]]]);
}
foreach([6=>12345,7=>99000] as $offset=>$amount){
    $save($company,'payments',Validation::record('payments',['channel'=>'Koçtaş','expectedDate'=>$today->modify("+$offset days")->format('Y-m-d'),
        'expectedCents'=>$amount,'status'=>'pending','source'=>'Fixture']));
}
foreach(['summary','sales','compare','anomaly','profit','payouts'] as $intent){
    check($service->answer($client,$other,$intent,'')==='','Cross-tenant '.$intent);
    check($service->answer($client+['websiteOnly'=>true],$company,$intent,'')==='','Website scope '.$intent);
}
$ai=new Omnigo\OmnigoAssistant($db);
check($ai->ask($client,$company,'Mağazaları karşılaştır')['status']==='denied','Restricted comparison');
check($ai->ask($client,$company,'Fiyat önerisi')['status']==='denied','Restricted pricing');
check($ai->ask($client,$company,'Peki dün?','günlük satışlar')['intent']==='sales','Period follow-up');
check($ai->ask($client,$company,'Bağlantı kontrolü')['status']==='denied','Restricted health check');
check($ai->ask($admin,$company,'Fiyatı değiştir')['status']==='unknown','No commands');
try{
    $ai->ask($client,$company+1,'Günlük özet');
    throw new RuntimeException('Cross-store request accepted');
}catch(Omnigo\HttpError $error){check($error->getCode()===403,'Cross-store status');}
check($service->answer($client,$company,'compare','')==='','Client comparison');
check($service->answer($admin+['company_id'=>$company],$company,'compare','')==='','Scoped comparison');
check(str_contains($service->answer($admin,$company,'compare',''),'Diğer mağaza'),'Administrator comparison');
check($service->answer($client,$company,'profit','')==='','Protected profit');
check(str_contains($service->answer($admin,$company,'profit',''),'yeterli'),'No profit estimate without orders');
foreach (['Kârlılığımız nasıl?'=>[29,0],'Bugün'=>[0,0],'günlük'=>[0,0],'dün'=>[1,1],'son 7 gün'=>[6,0]] as $query=>[$start,$end]) {
    $expected=$today->modify("-$start days")->format('d/m/Y').' – '.$today->modify("-$end days")->format('d/m/Y');
    check(str_starts_with($service->answer($admin,$company,'profit',$query),$expected),'Profit period '.$query);
}
$due=$today->modify('+6 days');
foreach([10000,2500] as $amount){
    $save($company,'payments',Validation::record('payments',['channel'=>'Hepsiburada','expectedDate'=>$due->format('Y-m-d'),
        'expectedCents'=>$amount,'status'=>'pending','source'=>'Fixture']));
}
$payouts=$service->answer($admin,$company,'payouts','');
$stamp=$due->format('d/m/Y');
check(str_contains($payouts,"Hepsiburada, $stamp · 125,00 TL")&&str_contains($payouts,"Koçtaş, $stamp · 123,45 TL")
    &&str_contains($payouts,"Gün toplamı, $stamp · 248,45 TL"),'Grouped payouts '.$payouts);
check(str_contains($payouts,'Beklenen ödeme tarihleri')&&str_contains($payouts,$today->modify('+6 days')->format('d/m/Y').' · 123,45 TL')&&!str_contains($payouts,$date),'Payout dates');
check(str_contains($payouts,'123,45 TL')&&!str_contains($payouts,'990,00 TL'),'Payout range '.$payouts);
$summary=$service->answer($client,$company,'summary','');
check(str_contains($summary,'200,00 TL')&&!preg_match('/private|250,00|iptal|iade|9.999/iu',$summary),'Projected sales '.$summary);
$anomaly=$service->answer($admin,$company,'anomaly','bugün');
check(str_contains($anomaly,'%50,0 düştü'),'Sales decline '.$anomaly);
check(!str_contains($summary,'Koçtaş'),'No detailed channels in overview');
$questions=['sales'=>'günlük satışlar','anomaly'=>'bugün ciro düşüşü'];
foreach(['sales','anomaly'] as $intent){
    foreach([$client,$admin] as $actor){
        $result=$service->answer($actor,$company,$intent,'bugün');
        check(preg_match('/Koçtaş · \d+ sipariş, Toplam Ciro 200,00 TL/u',$result)===1,'Channel projection '.$result);
        check(!preg_match('/private|250,00|iptal|iade|9.999|Trendyol/iu',$result),'Hidden sales details '.$result);
        $response=$ai->ask($actor,$company,$questions[$intent]);
        check($response['intent']===$intent&&($response['bars']??null)===[['label'=>'Koçtaş','cents'=>20000]],'Projected bars '.$intent.' '.$response['answer']);
    }
}
$policy=['roles'=>[$client['id']=>CustomerAccountRoles::LOGISTICS],'users'=>[$client['id']=>['overview'=>['view'=>true]]]];
$db->run('INSERT INTO company_profiles(company_id,payload) VALUES(?,?)',[$company,json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR)]);
$summary=$service->answer($client,$company,'summary','');
check(!str_contains($summary,'TL')&&str_contains($summary,'sipariş'),'Logistics count '.$summary);
check($service->answer($client,$company,'payouts','')==='','Logistics payouts');
foreach(['sales','anomaly'] as $intent){
    $result=$service->answer($client,$company,$intent,'bugün');
    check(!preg_match('/TL|ciro|200,00|400,00/iu',$result),'Logistics market visibility '.$result);
    check(!isset($ai->ask($client,$company,$questions[$intent])['bars']),'No logistics chart data');
}
$policy=['pages'=>array_fill_keys(['overview','overviewSales','analytics','payments'],'removed')];
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',[json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR),$company]);
foreach(['summary','sales','anomaly','payouts'] as $intent){
    check($service->answer($client,$company,$intent,'')==='','Hidden page '.$intent);
}
foreach($questions as $question){
    $response=$ai->ask($client,$company,$question);
    check($response['status']==='denied'&&!isset($response['bars']),'No denied data');
}
$ranking=$repo->createCompany('Ranking',['Koçtaş','n11','Pazarama','idefix','Trendyol','PTT AVM',...array_keys(Omnigo\DirectOrderSales::PROVIDERS)]);
foreach(['koctas'=>400,'n11'=>100,'pazarama'=>300,'idefix'=>200] as $provider=>$amount){
    $save($ranking,'sync_'.$provider,['startDate'=>$today->modify('-2 days')->format(DATE_ATOM),'watermark'=>gmdate('c'),'ordersPublished'=>true,'refundsVerified'=>true]);
    $save($ranking,'order_'.$provider,['createdAt'=>$date.'T00:00:00+03:00','orders'=>1,'grossCents'=>$amount,'cancelCents'=>0,'returnCents'=>0]);
}
// Keep the ranking test on six verified sources, alongside higher unverified direct feeds.
foreach(['trendyol'=>500,'pttavm'=>600] as $provider=>$amount){
    $save($ranking,'sync_'.$provider,['startDate'=>$today->modify('-2 days')->format(DATE_ATOM),'watermark'=>gmdate('c'),'ordersPublished'=>true]);
    $order=['externalId'=>'sample','createdAt'=>$date.'T00:00:00+03:00','orders'=>1,'grossCents'=>$amount,'cancelCents'=>0,'returnCents'=>0,
        'products'=>[['sku'=>'sample','title'=>'sample','quantity'=>1,'netQuantity'=>1,'grossCents'=>$amount,'cancelCents'=>0,'returnCents'=>0,'netCents'=>$amount,'pricing'=>['originalCents'=>$amount]]]];
    $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
        [$ranking,$provider,'sample',json_encode($order,JSON_THROW_ON_ERROR),gmdate('c')]);
}
foreach(['amazontr'=>800,'mediamarkt'=>700,'teknosa'=>0,'ciceksepeti'=>null] as $provider=>$amount){
    $key=Omnigo\DirectMarketplaceSyncAdapter::stateKey($ranking,$provider,'orders');
    $db->run('INSERT INTO application_preferences VALUES(?,?,1,0)',[$key,json_encode(['lastThrough'=>time()],JSON_THROW_ON_ERROR)]);
    $order=['externalId'=>'item','state'=>'SHIPPED','createdAt'=>$date.'T00:00:00+03:00','orders'=>1,'grossCents'=>$amount];
    $db->run('INSERT INTO recent_orders(company_id,provider,external_id,payload,updated) VALUES(?,?,?,?,?)',
        [$ranking,$provider,'item',json_encode($order,JSON_THROW_ON_ERROR),gmdate('c')]);
}
$ranked=$ai->ask($admin,$ranking,$questions['sales']);
$expected=$date>=Omnigo\SalesPolicy::START?[600,500,400,300,200]:[800,700,600,500,400];
check(array_column($ranked['bars']??[],'cents')===$expected,'Highest five positive channels '.$ranked['answer']);
echo "Assistant sales checks passed.\n";

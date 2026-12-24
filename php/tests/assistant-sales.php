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
$save($company,'sync_koctas',['startDate'=>$today->modify('-100 days')->format(DATE_ATOM),'watermark'=>gmdate('c')]);
foreach([[$company,$date,25000,5000],[$company,$previous,40000,0],[$other,$date,999999,0]] as [$store,$day,$gross,$cancel]){
    $save($store,'order_koctas',['createdAt'=>$day.'T00:00:00+03:00','orders'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>0,
        'products'=>[['sku'=>'private','title'=>'private','quantity'=>2,'netQuantity'=>1,'grossCents'=>$gross,'cancelCents'=>$cancel,'returnCents'=>0,'netCents'=>$gross-$cancel]]]);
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
$payouts=$service->answer($admin,$company,'payouts','');
check(str_contains($payouts,'123,45 TL')&&!str_contains($payouts,'990,00 TL'),'Payout range '.$payouts);
$summary=$service->answer($client,$company,'summary','');
check(str_contains($summary,'200,00 TL')&&!preg_match('/private|250,00|iptal|iade|9.999/iu',$summary),'Projected sales '.$summary);
$anomaly=$service->answer($admin,$company,'anomaly','bugün');
check(str_contains($anomaly,'%50,0 düştü'),'Sales decline '.$anomaly);
check(!str_contains($summary,'Koçtaş'),'No detailed channels in overview');
foreach(['sales','anomaly'] as $intent){
    foreach([$client,$admin] as $actor){
        $result=$service->answer($actor,$company,$intent,'bugün');
        check(preg_match('/Koçtaş · \d+ sipariş, Toplam Ciro 200,00 TL/u',$result)===1,'Channel projection '.$result);
        check(!preg_match('/private|250,00|iptal|iade|9.999|Trendyol/iu',$result),'Hidden sales details '.$result);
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
}
$policy=['pages'=>array_fill_keys(['overview','overviewSales','analytics','payments'],'removed')];
$db->run('UPDATE company_profiles SET payload=? WHERE company_id=?',[json_encode(['workspacePolicy'=>$policy],JSON_THROW_ON_ERROR),$company]);
foreach(['summary','sales','anomaly','payouts'] as $intent){
    check($service->answer($client,$company,$intent,'')==='','Hidden page '.$intent);
}
echo "Assistant sales checks passed.\n";

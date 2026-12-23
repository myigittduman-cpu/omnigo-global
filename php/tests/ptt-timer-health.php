<?php
declare(strict_types=1);

use Omnigo\{Database,FinanceSchema,FinanceStore,MarketplaceServiceHealth,UpcomingPayoutAdapter};
require dirname(__DIR__).'/bootstrap.php';

function expectTimer(bool $condition,string $reason):void
{
    if(!$condition)throw new RuntimeException($reason);
}

$db=new Database(['dsn'=>'sqlite::memory:']);
$db->pdo->exec(file_get_contents(__DIR__.'/schema.sqlite.sql'));
FinanceSchema::install($db);
$finance=new FinanceStore($db);
$policy=['stores'=>[]];
$stores=[
    'fiesta'=>[7,'FIESTA ANKASTRE',0],
    'terzioglu'=>[12,'TERZİOĞLU SHOP',600],
    'vizyona'=>[16,'VİZYONA',300],
    'other'=>[20,'OTHER STORE',0],
];
$hour=strtotime('2026-12-23T12:00:00+03:00');
foreach($stores as $slug=>[$company,$name,$offset]){
    $db->run('INSERT INTO companies(id,name) VALUES(?,?)',[$company,$name]);
    $db->run('INSERT INTO records(id,company_id,kind,payload,updated) VALUES(?,?,?,?,?)',[$company,$company,'integration_pttavm','{}',gmdate('c')]);
    if($slug==='other')continue;
    $policy['stores'][$slug]=[
        'companyId'=>$company,'connection'=>$company.':1','address'=>'192.0.2.18','digest'=>hash('sha256',$slug),
    ];
}
$inspect=static function(int $company,int $now,array $settings,bool $configured=true,bool $active=true,string $provider='pttavm')use($db):array{
    $health=new MarketplaceServiceHealth($db,$settings,static fn():int=>$now);
    return $health->channel($company,$provider,[],[],$configured,$active)['payouts'];
};
foreach($stores as $slug=>[$company,$name,$offset]){
    $slot=$hour+$offset;
    $initial=$inspect($company,$slot,$policy);
    if($slug==='other'){
        expectTimer($initial['status']==='manual'&&$initial['nextRunAt']===null,'Unrelated store');
        continue;
    }
    expectTimer($initial['status']==='waiting'&&!$initial['readVerified']&&$initial['lastSuccessAt']===null&&$initial['count']===null,'No invented receipt');
    $key=UpcomingPayoutAdapter::stateKey('pttavm');
    $empty=['checkedAt'=>$slot+10,'connection'=>$company.':1','days'=>[],'carryForward'=>[]];
    $finance->writeState($company,$key,['published'=>$empty],null);
    $seen=$inspect($company,$slot+60,$policy);
    expectTimer($seen['status']==='no_records'&&$seen['readVerified']&&strtotime($seen['lastSuccessAt'])===$slot+10
        &&$seen['count']===0&&!isset($seen['coverage']),'Verified empty schedule keeps its real read time');
    expectTimer($inspect($company,$slot+2200,$policy)['status']==='stale','Empty reports also expire');
    $snapshot=['checkedAt'=>$slot+25,'connection'=>$company.':1','days'=>[],'carryForward'=>['2026-12-24'=>-100]];
    $finance->writeState($company,UpcomingPayoutAdapter::stateKey('pttavm'),['published'=>$snapshot],$finance->state($company,$key));
    foreach([25,899,900,1799,1800,2039,2040,2700,3599] as $seconds){
        $now=$slot+$seconds;
        $result=$inspect($company,$now,$policy);
        $expected=$slot+(intdiv($seconds,900)+1)*900;
        expectTimer($result['nextRunAt']===gmdate(DATE_ATOM,$expected),'Timer drift '.$slug);
        expectTimer($result['status']===($seconds>=2040?'stale':'probe')&&$result['readVerified']===($seconds<2040),'Two missed slots plus grace');
        expectTimer($result['lastSuccessAt']===gmdate(DATE_ATOM,$slot+25)&&$result['count']===0,'Zero days still verified');
        expectTimer(str_contains($result['message'],'15 dakikada')&&str_contains($result['message'],'Devreden bakiye'),'Timer and carry');
        if($seconds>=2040)expectTimer(str_contains($result['message'],'satıcı oturumunu'),'Stale guidance');
        expectTimer(!str_contains(json_encode($result,JSON_THROW_ON_ERROR),$policy['stores'][$slug]['digest']),'Policy privacy');
    }
    $normal=$inspect($company,$slot+2100,[]);
    expectTimer($normal['status']==='probe'&&$normal['nextRunAt']===null,'Legacy manual source unchanged');
    $wrong=$policy;
    $wrong['stores'][$slug]['connection']=$company.':2';
    expectTimer($inspect($company,$slot+2100,$wrong)===$normal,'Connection revision must match');
    $wrong=['stores'=>[($slug==='fiesta'?'vizyona':'fiesta')=>$policy['stores'][$slug]]];
    expectTimer($inspect($company,$slot+2100,$wrong)===$normal,'Wrong store name');
    expectTimer($inspect($company,$slot+200,$policy,false)['nextRunAt']===null,'Not configured');
    expectTimer($inspect($company,$slot+200,$policy,true,false)['status']==='inactive','Inactive');
}
$db->run("INSERT INTO records(id,company_id,kind,payload,updated) VALUES(100,7,'integration_idefix','{}',?)",[gmdate('c')]);
$finance->writeState(7,UpcomingPayoutAdapter::stateKey('idefix'),['published'=>['checkedAt'=>$hour,'connection'=>'100:1','days'=>[]]],null);
expectTimer($inspect(7,$hour+100,$policy,true,true,'idefix')===$inspect(7,$hour+100,[],true,true,'idefix'),'Idefix unaffected');
echo "PTT timer scope, cadence, freshness and fallback passed.\n";

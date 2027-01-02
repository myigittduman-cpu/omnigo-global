<?php
declare(strict_types=1);
namespace Omnigo;
require_once $argv[1].'/Http.php';
require_once $argv[1].'/DeliveryCipher.php';
require_once $argv[1].'/WebsitePricing.php';
require_once __DIR__.'/WebsiteShoppers.php';
final class Database {
    public function __construct(public \PDO $db){}
    public function all(string $sql,array $params):array {
        $get=$this->db->prepare($sql);
        $get->execute($params);
        return $get->fetchAll(\PDO::FETCH_ASSOC);
    }
}
function check(bool $ok):void {if(!$ok)throw new \RuntimeException('Check failed on line '.debug_backtrace(0,1)[0]['line']);}
function rejects(int $expected, callable $call):void {
    try{$call();}catch(HttpError $error){check($expected===$error->getCode());return;}
    throw new \RuntimeException('Expected rejection on line '.debug_backtrace(0,1)[0]['line']);
}
$db=new \PDO('sqlite::memory:');
$store=new WebsiteShoppers($db,4,str_repeat('a',32),random_bytes(32));
$other=new WebsiteShoppers(new \PDO('sqlite::memory:'),8,str_repeat('b',32),random_bytes(32));
$fixture=['email'=>'customer@example.invalid','name'=>'Deneme Müşteri','phone'=>'+90 555 555 5555','accepted'=>true,'password'=>bin2hex(random_bytes(15))];
$deliver=function($to,$purpose,$value)use(&$otp,$fixture){check($to===$fixture['email']);$otp=$value;return true;};
$call=fn($action,$data=[],$session='')=>$store->visitor(['action'=>$action]+$data+$fixture,$session,'test',$deliver);
rejects(422,fn()=>$call('register',['code'=>'999999']));
$call('code',['purpose'=>'register']);
rejects(422,fn()=>$call('register',['code'=>$otp,'accepted'=>false]));
rejects(422,fn()=>$call('register',['code'=>'000000']));
$session=$call('register',['code'=>$otp])['token'];
rejects(422,fn()=>$call('register',['code'=>$otp]));
check($call('current',[],$session)['customer']['name']===$fixture['name']);
check($other->visitor(['action'=>'current'],$session,'test',$deliver)['customer']===null);
check($store->counts(time()-60)['registrations']===1);
check($call('profile',['name'=>'Test Müşteri'],$session)['customer']['name']==='Test Müşteri');
$call('logout',[],$session);
check(!$call('current',[],$session)['customer']);
rejects(401,fn()=>$call('login',['password'=>bin2hex(random_bytes(12))]));
$token=$call('login')['token'];
$row=$store->customers(0)['items'][0];
check(!isset($row['password'])&&!isset($row['identity']));
check(!str_contains(json_encode($db->query('SELECT * FROM shoppers')->fetchAll()),$fixture['email']));
$store->manage(['action'=>'update','note'=>'Private']+$row);
rejects(409,fn()=>$store->manage(['action'=>'inactive']+$row));
check(!isset($call('current',[],$token)['customer']['note']));
$call('code',['purpose'=>'reset']);
$pass=bin2hex(random_bytes(16));
$token2=$call('reset',['code'=>$otp,'password'=>$pass])['token'];
check(!$call('current',[],$token)['customer']);
rejects(401,fn()=>$call('login'));
$transition=fn($action)=>$store->manage(['action'=>$action]+$store->customers(0)['items'][0]);
$transition('inactive');
check(!$call('current',[],$token2)['customer']);
rejects(401,fn()=>$call('login',['password'=>$pass]));
$transition('active');
check($call('login',['password'=>$pass])['customer']['email']===$fixture['email']);
$transition('archived');
rejects(409,fn()=>$store->manage(['action'=>'create']+$fixture));
$store->manage(['action'=>'create','email'=>'new@example.invalid']+$fixture);
check(count($store->customers(0)['items'])===2);
$today=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Istanbul')))->format('m-d');
$store->manage(['action'=>'update','birthday'=>'2000-'.$today]+$store->customers(0)['items'][0]);
$birthdays=$store->birthdays(['rows'=>[['new@example.invalid','test',2]]]);
check(count($birthdays['rows'])===1&&$birthdays['rows'][0][2]===0);
check(count($store->customerSheet(['new@example.invalid'=>[],'visitor@example.invalid'=>[]],true))===1);
$orders=new Database(new \PDO('sqlite::memory:'));
$orders->db->exec('CREATE TABLE website_orders(project_key TEXT,order_key TEXT,payload TEXT,status TEXT,method TEXT,total_cents INTEGER,created TEXT)');
$insert=$orders->db->prepare("INSERT INTO website_orders VALUES(?,?,'','paid','paytr',100,'2026-12-01')");
for ($i=0;$i<502;$i++) $insert->execute(['first',(string)$i]);
$insert->execute(['second','x']);
$orders->db->exec("UPDATE website_orders SET status='cancelled' WHERE order_key='1'");
$seen=iterator_to_array(WebsiteShoppers::orders($orders,'first'));
check(count($seen)===501&&count(array_unique(array_column($seen,'order_key')))===501);
$market=['catalog'=>[['sku'=>'M11','key'=>'example','title'=>'Sample','priceCents'=>10000],['sku'=>'M22','key'=>'blank','title'=>'Zero','priceCents'=>0]],
    'modules'=>['regions'=>[['name'=>'İç Anadolu','cities'=>'Kayseri, Ankara','fee'=>300]],'pickup'=>[['name'=>'Shop','city'=>'Ankara']]]];
$choice=['city'=>'KAYSERİ','district'=>'','pickup'=>'','coupon'=>'','source'=>'','campaign'=>''];
$quote=fn($opts=[],$final=false)=>$store->regionalQuote($market,['example'=>2],'bankTransfer',$opts+$choice,$final);
$rule=['sku'=>'M11','amount'=>'80.25','region'=>'Kayseri'];
$store->options('localPrices',['version'=>0,'rows'=>[$rule]],$market);
check($quote()['totalCents']===20300);
foreach([['sku'=>'M22'],['region'=>'Berlin'],['amount'=>'0.00'],['sku'=>'unknown']] as $bad) {
    rejects(422,fn()=>$store->options('localPrices',['version'=>1,'rows'=>[$bad+['enabled'=>true]+$rule]],$market));
}
$active=['enabled'=>true]+$rule;
$store->options('localPrices',['version'=>1,'rows'=>[['amount'=>'85','region'=>'İç Anadolu']+$active,$active]],$market);
check($quote()['totalCents']===16350&&$quote()['unitPrices']['example']===8025);
check($quote([],true)['totalCents']===$quote()['totalCents']);
check($quote(['city'=>'Ankara'])['totalCents']===17300);
check($quote(['pickup'=>'Shop'])['totalCents']===17000);
check($quote(['city'=>'İstanbul'])['totalCents']===20000);
check($quote(['city'=>''])['subtotalCents']===20000);
rejects(422,fn()=>$quote(['city'=>''],true));
rejects(422,fn()=>$quote(['city'=>'Berlin'],true));
check($other->regionalQuote($market,['example'=>2],'bankTransfer',$choice,true)['totalCents']===20300);
$card=['PayTR','100','20','15.50','2025-01-01','2099-12-31'];
check(WebsiteShoppers::cardDiscount($quote(),$card)['totalCents']===14800);
check(WebsiteShoppers::cardDiscount(['coupon'=>'TEST']+$quote(),$card)['discountCents']===0);
check(WebsiteShoppers::cardDiscount($quote(),null)['totalCents']===16350);
check($store->options('mediaEpoch',['version'=>0])['version']===1);
rejects(409,fn()=>$store->options('mediaEpoch',['version'=>0]));
echo "OK: TR quotes, region precedence, order total, pickup, card, customer reports, cache\n";
$words=['version'=>0,'rows'=>[['label'=>'register','value'=>'Üye ol']]];
check($store->options('words',$words)['version']===1);
check($store->options('words')['rows']===$words['rows']);
rejects(409,fn()=>$store->options('words',$words));
check($store->options('mediaRules',['version'=>0,'rows'=>[['photoKey'=>'parentCover','value'=>'on']]])['version']===1);
rejects(422,fn()=>$store->options('mediaRules',['version'=>1,'rows'=>[['photoKey'=>'parentCover','value'=>'wrong']]]));
rejects(422,fn()=>$store->options('geo',['version'=>0,'rows'=>[['country'=>'DE','target'=>'https://example.org']]]));
$call('code',['purpose'=>'reset']);
$call('code',['purpose'=>'reset']);
rejects(429,fn()=>$call('code',['purpose'=>'reset']));
echo "OK: OTP, session, logout, profile, store boundary, revocation, reset, administration, rate limits\n";

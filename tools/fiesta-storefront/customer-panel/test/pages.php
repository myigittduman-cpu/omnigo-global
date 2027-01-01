<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);
final class PortalConfiguration{public static function load(string $file):array{return ['portals'=>['admin'=>'https://admin.example.test']];}}
require __DIR__.'/pages-network.php';
function must(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
function reject(callable $fn,int $status):void{
    try{$fn();}catch(HttpError $e){must($e->getCode()===$status,$e->getMessage());return;}
    throw new \RuntimeException('Access unexpectedly granted');
}
ini_set('zend.exception_ignore_args','1');
$root=sys_get_temp_dir().'/og-private-'.bin2hex(random_bytes(12));
try{
    $portal=$argv[1];require $portal.'/bootstrap.php';
    $source=$argv[2]??dirname(__DIR__).'/src';
    foreach(['WebsiteSpaceshipDns','WebsiteManagedDns','WebsiteDnsProof','WebsitePagesApi','WebsitePagesAssets','WebsitePages','WebsiteOwnerAccess','WebsitePanelMember','WebsiteDomainLogin','WebsiteOwnerOperations','WebsiteOwnerDomain','WebsiteRecovery','WebsiteRecoveryArchive','WebsitePanel'] as $name){
        $path=$source.'/'.$name.'.php';
        if(!is_file($path))$path=dirname(__DIR__).'/src/'.$name.'.php';
        require_once $path;
    }
    foreach(['WebsiteDomains','SystemHealthActions','SystemBackupJob'] as $name)if(is_file($source.'/'.$name.'.php'))require_once $source.'/'.$name.'.php';
    if(!mkdir($root,0700)||!mkdir($root.'/backups',0700))throw new \RuntimeException();
    $_SERVER['HTTP_HOST']='admin.example.test';
    putenv('OMNIGO_WEBSITE_MANAGEMENT=1');
    $db=new Database(['dsn'=>'sqlite::memory:']);
    $schema=file_get_contents($portal.'/tests/schema.sqlite.sql');if(!$schema)throw new \RuntimeException();
    $db->pdo->exec($schema);
    AccountSettingsSchema::install($db);AccountDirectorySchema::ensure($db);
    WebsiteSchema::install($db);WebsitePanelMember::install($db);WebsiteOwnerDomain::install($db);
    $db->run("INSERT INTO companies VALUES(4,'Fiesta Ankastre'),(5,'Example'),(6,'Other')");
    $db->run("INSERT INTO users VALUES(1,'owner@example.test','Owner','test','admin',NULL),(2,'manager@example.test','Manager','test','admin',NULL),(3,'sample@example.test','Client','test','client',5)");
    $db->run('INSERT INTO website_panel_owner VALUES(1,1)');
    $db->run('INSERT INTO company_profiles(company_id,payload) VALUES(5,?)',[json_encode(['websiteAccountId'=>3])]);
    $owner=['id'=>1,'role'=>'admin'];$manager=['id'=>2,'role'=>'admin'];$client=['id'=>3,'role'=>'client'];
require __DIR__.'/pages-fixture.php';
    $provider=new PagesFixture();
    $service=new WebsiteOwnerDomain($db,$root,$provider(...));
    $account=bin2hex(random_bytes(16));
    $token=bin2hex(random_bytes(20));
    $config=['action'=>'pagesConnect','account'=>$account,'token'=>$token];
    $setup=['hostname'=>'www.shop.example.org','project'=>'new'];
    foreach([$manager,$client] as $other){
        reject(fn()=>$service->configure($other,5,$config),403);
        reject(fn()=>$service->prepare($other,5,$setup,true),403);
        reject(fn()=>$service->advance($other,5,[]),403);
    }
    reject(fn()=>$service->prepare($owner,5,$setup,true),409);
    must(!$provider->calls,'No calls before access');
    must(file_put_contents($root.'/backup.key',random_bytes(32))===32,'key');
    $provider->denied=true;
    reject(fn()=>$service->configure($owner,5,$config),403);
    must(!$service->overview($owner,5)['pages']['connected'],'denied token');
    $provider->denied=false;
    $service->configure($owner,4,$config);
    $pages=$service->overview($owner,5)['pages'];
    must($pages['connected']&&!str_contains(json_encode($pages),$account)&&!str_contains(json_encode($db->all('SELECT * FROM website_pages_connection')),$token),'encrypted account');
    $setup['connection']=$pages['revision'];
    reject(fn()=>$service->configure($owner,5,$config),409);
    reject(fn()=>$service->prepare($owner,5,['hostname'=>'www.fiestaankastre.com']+$setup,true),409);
    reject(fn()=>$service->prepare($owner,5,['hostname'=>'yonetim.omnigoglobal.com']+$setup,true),400);
    $service->prepare($owner,5,$setup,true);
    $view=fn()=>$service->overview($owner,5);
    $domain=$view()['domain'];
    $input=['revision'=>$domain['revision'],'action'=>'pagesRetry'];
    $run=fn()=>$service->advance($owner,5,$input);
    reject(fn()=>$service->advance($owner,6,$input),409);
    reject(fn()=>$service->advance($owner,5,['revision'=>'old']+$input),409);
    reject(fn()=>$service->prepare($owner,5,$input+$setup,true),409);
    reject(fn()=>$service->verify($owner,5,$input),409);
    $parallel=new WebsiteOwnerDomain($db,$root,$provider(...));
    $queueLock=new WebsitePages($db,$db,$root);
    $queueLock->locked(fn()=>reject(fn()=>$parallel->work(),409));
    must($view()['pages']['job']['phase']==='create','busy queue must not advance');
    $service->work();
    must($view()['pages']['job']['phase']==='upload','CLI create');
    $callsBefore=count($provider->calls);
    $parallel->work();
    must($view()['pages']['job']['phase']==='upload'&&count($provider->calls)===$callsBefore,
        'overlapping minute and maintenance ticks must not deploy twice');
    $provider->swap=true;
    $run();
    must($view()['pages']['job']['error']!==''&&!$provider->worker,'identity check');
    $provider->swap=false;$provider->foreign=true;
    $run();
    must($view()['pages']['job']['error']!==''&&!$provider->worker,'existing project not modified');
    $provider->foreign=false;
    for($i=0;$i<6;$i++)must(copy($argv[3].'/website-panel-template-'.$i.'.b64',$root.'/website-panel-template-'.$i.'.b64'),'template');
    must(copy($argv[4],$root.'/website-pages-assets.json'),'manifest');
    $provider->lost=true;
    $run();
    must($provider->worker!==null&&$view()['pages']['job']['error']!=='','lost upload response');
    $provider->lost=false;
    $run();
    must($view()['pages']['job']['phase']==='build'&&!str_contains($provider->worker,$token),'resumed without leaking token');
    must(count(array_filter($provider->calls,fn($v)=>str_ends_with($v,'/deployments')))===1,'duplicate upload');
    if(!empty($argv[5])){
        file_put_contents($argv[5].'.mjs',$provider->worker);
        file_put_contents($argv[5].'.json',json_encode(['manifest'=>$provider->manifest,'domain'=>$domain],JSON_THROW_ON_ERROR));
    }
    $run();$run();
    must($view()['pages']['job']['phase']==='dns'&&$provider->host===$setup['hostname'],'custom domain');
    $row=$db->one('SELECT * FROM website_owner_domains WHERE company_id=5');
    PagesNetwork::$host=$row['host'];
    PagesNetwork::$aliases=[strtoupper($row['target']).'.'];
    PagesNetwork::$body=$row['proof'];
    $run();
    must(!$view()['domain']['active']&&!WebsiteDomainLogin::loginUrl($db,5),'no early binding');
    $service->configure($owner,5,['action'=>'pagesDisconnect','connection'=>$pages['revision']]);
    must(!$view()['pages']['connected'],'disconnect');
    reject(fn()=>$run(),409);
    reject(fn()=>$service->configure($owner,5,['account'=>bin2hex(random_bytes(16))]+$config),409);
    $service->configure($owner,5,$config);
    must(PagesNetwork::$probes===0,'no probe before TXT');
    PagesNetwork::$txt='omnigo-site='.$row['token'];
    $calls=count($provider->calls);
    PagesNetwork::$aliases[]='other.pages.dev';
    $run();
    must(PagesNetwork::$probes===0&&!$view()['domain']['active'],'conflicting CNAME');
    PagesNetwork::$aliases=[$row['target']];
    PagesNetwork::$address='127.0.0.1';
    $run();
    must(PagesNetwork::$probes===0&&!$view()['domain']['active'],'private IP');
    PagesNetwork::$address='1.1.1.1';
    PagesNetwork::$status=302;
    $run();
    must(!$view()['domain']['active'],'redirect');
    PagesNetwork::$status=200;
    PagesNetwork::$body='incorrect';
    $run();
    must(!$view()['domain']['active']&&count($provider->calls)===$calls,'wrong site proof');
    PagesNetwork::$body=$row['proof'];
    $provider->swap=true;
    $run();
    must(!$view()['domain']['active']&&$view()['pages']['job']['error']!=='','wrong project after upload');
    $provider->swap=false;
    $provider->foreign=true;
    $run();
    must(!$view()['domain']['active']&&$view()['pages']['job']['error']!=='','replaced deployment');
    $provider->foreign=false;
    $run();
    must(!$view()['domain']['active']&&$view()['pages']['job']['error']==='','pending certificate');
    $provider->domainStatus='active';
    $provider->host='other.example.org';
    $run();
    must(!$view()['domain']['active'],'wrong active domain');
    $provider->host=$row['host'];
    $provider->denied=true;
    $run();
    must(!$view()['domain']['active']&&$view()['pages']['job']['error']!=='','revoked access');
    $provider->denied=false;
    must(WebsiteDnsProof::check($row,fn():bool=>true)['route'],'direct CNAME');
    PagesNetwork::$aliases=[];
    $provider->domainStatus='pending';
    $run();
    must(!$view()['domain']['active']&&$view()['pages']['job']['error']==='','flattened record pending');
    $provider->domainStatus='active';
    must(PagesNetwork::$dnsQueries===0,'no redundant query or retry for private address');
    PagesNetwork::$missing=true;
    must(!WebsiteDnsProof::check($row,fn():bool=>false)['https']&&PagesNetwork::$dnsQueries===0,'inactive project');
    must(!WebsiteDnsProof::check($row)['https']&&PagesNetwork::$dnsQueries===0,'manual setup');
    $answer=static fn(string $target,string $ip):array=>['Status'=>0,'Answer'=>[
        ['type'=>5,'name'=>$row['host'].'.','data'=>$target.'.'],['type'=>1,'name'=>$target.'.','data'=>$ip]
    ]];
    foreach([['Status'=>3],$answer('other.pages.dev','1.1.1.1'),$answer($row['target'],'127.0.0.1'),
        $answer($row['target'],'10.0.0.1'),['TC'=>true]+$answer($row['target'],'1.1.1.1')] as $reply){
        PagesNetwork::$reply=$reply;
        must(!WebsiteDnsProof::check($row,fn():bool=>true)['https'],'untrusted DNS response');
    }
    PagesNetwork::$reply=$answer($row['target'],PagesNetwork::$address);
    $signed=static fn(string $host,int $type,string $data):array=>[
        'Status'=>0,'AD'=>true,'Question'=>[['name'=>$host.'.','type'=>$type]],
        'Answer'=>[['name'=>$host.'.','type'=>$type,'data'=>$data]]
    ];
    $records=['TXT'=>$signed('_omnigo.'.$row['host'],16,'"'.PagesNetwork::$txt.'"'),
        'CNAME'=>$signed($row['host'],5,$row['target'].'.')];
    PagesNetwork::$signedReplies=$records;
    $managed=static fn():array=>WebsiteDnsProof::check($row,fn():bool=>true);
    $probes=PagesNetwork::$probes;
    $queries=PagesNetwork::$dnsQueries;
    $original=PagesNetwork::$txt;
    PagesNetwork::$txt='different proof';
    must(!$managed()['txt'],'existing TXT must not be replaced');
    PagesNetwork::$txt=$original;
    PagesNetwork::$noTxt=true;
    PagesNetwork::$aliases=['another.pages.dev'];
    must(!$managed()['https'],'local alias conflict');
    PagesNetwork::$aliases=[];
    PagesNetwork::$missing=false;
    must(!$managed()['https'],'local address conflict');
    PagesNetwork::$missing=true;
    must(!WebsiteDnsProof::check($row)['https']&&!WebsiteDnsProof::check($row,fn():bool=>false)['https']&&
        PagesNetwork::$dnsQueries===$queries,'signed fallback only after project confirmation');
    foreach(['TXT','CNAME'] as $recordType){
        foreach([['AD'=>false],['CD'=>true],['TC'=>true],['Question'=>'invalid'],['Status'=>2],
            ['Answer'=>array_merge($records[$recordType]['Answer'],$records[$recordType]['Answer'])],
            ['Answer'=>[['name'=>'other.example.org']+$records[$recordType]['Answer'][0]]],
            ['Answer'=>[['data'=>'incorrect']+$records[$recordType]['Answer'][0]]]] as $invalid){
            PagesNetwork::$signedReplies[$recordType]=$invalid+$records[$recordType];
            must(!$managed()['https'],'reject unverified or conflicting DNS');
        }
        PagesNetwork::$signedReplies=$records;
    }
    PagesNetwork::$reply=$answer($row['target'],'192.168.0.1');
    must(!$managed()['https']&&PagesNetwork::$probes===$probes,'private address not probed');
    PagesNetwork::$reply=$answer($row['target'],PagesNetwork::$address);
    PagesNetwork::$body='wrong project';
    must(!$managed()['https'],'signed records never replace HTTPS proof');
    PagesNetwork::$body=$row['proof'];
    must($managed()===['txt'=>true,'route'=>true,'https'=>true],'signed records while local DNS is empty');
    PagesNetwork::$noTxt=false;
    PagesNetwork::$signedReplies=[];
    PagesNetwork::$body='another site';
    must(!WebsiteDnsProof::check($row,fn():bool=>true)['https'],'DNS never replaces HTTPS proof');
    PagesNetwork::$body=$row['proof'];
    $db->run('UPDATE website_pages_jobs SET checked=0');
    $service->work();
    PagesNetwork::$missing=false;
    must(PagesNetwork::$edgeLookups===0,'automatic activation skips edge lookups');
    must(!WebsiteDnsProof::check($row)['route'],'manual flattened record needs edge proof');
    PagesNetwork::$edge='1.0.0.1';
    must(WebsiteDnsProof::check($row)['route'],'manual second proof');
    must($view()['domain']['active']&&$view()['pages']['job']===null&&$view()['entry']==='https://www.shop.example.org/admin/login','automatic verified login');
    must(WebsitePanel::entryFor($db,4)==='fiesta'&&WebsitePanel::entryFor($db,5)==='shop-5','isolation');
    must($db->one('SELECT published_version FROM website_projects WHERE company_id=5')['published_version']===null,'no draft publication');
    must(!str_contains(json_encode($db->all('SELECT * FROM audit')),$token),'audit privacy');
    reject(fn()=>$service->prepare($owner,5,['connection'=>$view()['pages']['revision']]+$setup,true),409);
    require __DIR__.'/pages-managed.php';
    checkManaged($db,$root,$owner,$manager,$client,$account,$token);
    require __DIR__.'/pages-spaceship.php';
    checkSpaceship($db,$root,$owner,$manager,$client);
    require_once $source.'/WebsiteSpaceshipClient.php';
    require_once $source.'/WebsiteDomainPurchase.php';
    require __DIR__.'/pages-registration.php';
    checkRegistration($db,$root,$owner,$manager,$client);
    echo "PASS owner, encryption, worker, identity, retry, custom domain, DNS, automatic activation and isolation\n";
}catch(\Throwable $e){
    echo get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage()."\n";
    foreach(array_slice($e->getTrace(),0,4) as $item)echo basename($item['file']??'').':'.($item['line']??0)."\n";
    $failed=true;
}finally{if(is_dir($root))BackupFiles::removeStaging($root);}
if(isset($failed))exit(1);

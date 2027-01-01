<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);

final class SpaceshipFixture
{
    public array $items=[['name'=>'@','type'=>'MX','exchange'=>'mx.example.org']];
    public int $writes=0;
    public int $status=200;
    public bool $partial=false;
    public bool $delegated=true;
    public bool $lost=false;
    public bool $lostAfterSave=false;
    public int $reads=0;
    public int $delay=0;
    public array $queuedReads=[];
    public bool $occupied=false;
    public PagesFixture $pages;
    public function __construct(){$this->pages=new PagesFixture();}
    public function __invoke(string $verb,string $path,array|string|null $payload,bool $jwt):array
    {
        if(str_starts_with($path,'/lookup/')){
            [,,$host,$type]=explode('/',$path);
            $answers=[];
            if($type==='NS'){
                foreach($this->delegated?['launch2.spaceship.net.','launch1.spaceship.net.']:['other.example.org'] as $ns){
                    $answers[]=['type'=>2,'name'=>$host.'.','data'=>$ns];
                }
            }elseif($this->occupied)$answers[]=['type'=>1,'name'=>$host,'data'=>'192.0.2.1'];
            return [200,json_encode(['Status'=>0,'Question'=>[['name'=>$host]],'Answer'=>$answers],JSON_THROW_ON_ERROR)];
        }
        must(!str_starts_with($path,'/zones'),'no Cloudflare DNS writes or zone creation');
        if(!str_starts_with($path,'/v1/'))return ($this->pages)($verb,$path,$payload,$jwt);
        must(!$jwt&&$path==='/v1/dns/records/new-shop.example.org'.($verb==='GET'?'?take=500&skip=0':''),'scoped DNS requests');
        if($verb==='GET'){
            $this->reads++;
            $code=array_shift($this->queuedReads)??$this->status;
            return [$code,json_encode(['items'=>$this->items,'total'=>count($this->items)+(int)$this->partial],JSON_THROW_ON_ERROR),$this->delay];
        }
        $data=json_decode($payload,true,8,JSON_THROW_ON_ERROR);
        must($verb==='PUT'&&$data['force']===false&&$data['items']!==[],'non-forced save');
        foreach($data['items'] as $item){
            must(!in_array($item['name'],array_column($this->items,'name'),true),'existing record protected');
            must(($item['name']==='www'&&$item['type']==='CNAME'&&str_ends_with($item['cname'],'.pages.dev'))||
                ($item['name']==='_omnigo.www'&&$item['type']==='TXT'&&str_starts_with($item['value'],'omnigo-site=')),'only www and TXT');
            $this->writes++;
            $this->items[]=$item;
            if($this->lost){$this->lost=false;return [502,''];}
        }
        if($this->lostAfterSave){$this->lostAfterSave=false;return [504,''];}
        return [204,''];
    }
}

function checkSpaceship(Database $db,string $root,array $owner,array $manager,array $client):void
{
    $db->run("INSERT INTO companies VALUES(7,'New Shop')");
    $fixture=new SpaceshipFixture();
    $service=new WebsiteOwnerDomain($db,$root,$fixture(...));
    $view=fn()=>$service->overview($owner,7);
    $connect=['action'=>'spaceshipConnect','probe'=>'new-shop.example.org','connection'=>$view()['pages']['revision'],
        'key'=>bin2hex(random_bytes(18)),'secret'=>bin2hex(random_bytes(32))];
    foreach([$manager,$client] as $other)reject(fn()=>$service->configure($other,7,$connect),403);
    foreach([401,403,404] as $code){
        $fixture->status=$code;
        reject(fn()=>$service->configure($owner,7,$connect),409);
    }
    $fixture->status=200;
    reject(fn()=>$service->configure($owner,7,['key'=>"invalid\r\nkey"]+$connect),400);
    $fixture->queuedReads=[503,200];
    $service->configure($owner,7,$connect);
    must(!$fixture->queuedReads,'transient connection probe recovered');
    reject(fn()=>$service->configure($owner,7,$connect),409);
    $config=$view()['pages'];
    must($config['spaceshipConnected']&&$config['spaceshipChecked']&&$config['dnsConnected']&&!$config['cloudflareDnsConnected'],'Spaceship only');
    $input=['hostname'=>'new-shop.example.org','connection'=>$config['revision']];
    $launch=$service->quickStart($owner,7,$input);
    must(!empty($launch['login'])&&!isset($service->quickStart($owner,7,$input)['login']),'only one user');
    $run=fn()=>$service->advance($owner,7,['action'=>'pagesRetry','revision'=>$view()['domain']['revision']]);
    $job=fn()=>$view()['pages']['job'];
    $advanceClock=static function()use($db):void{
        $state=json_decode($db->one('SELECT checks FROM website_pages_jobs WHERE company_id=7')['checks'],true,8,JSON_THROW_ON_ERROR);
        if(isset($state['spaceshipRetry']))$state['spaceshipRetry']['at']=time()-1;
        $db->run('UPDATE website_pages_jobs SET checked=0,checks=? WHERE company_id=7',[json_encode($state,JSON_THROW_ON_ERROR)]);
    };
    $disconnect=['action'=>'spaceshipDisconnect','connection'=>$config['revision']];
    reject(fn()=>$service->configure($owner,7,$disconnect),409);
    foreach(['delegated','partial','occupied'] as $flag){
        $fixture->$flag=!$fixture->$flag;
        $run();
        must($view()['pages']['job']['error']!==''&&!$fixture->writes,'stop on bad preflight');
        $fixture->$flag=!$fixture->$flag;
    }
    foreach(['@','*','www','_omnigo.www','WWW.new-shop.example.org.'] as $name){
        $fixture->items[]=['type'=>'A','name'=>$name];
        $run();
        must($view()['pages']['job']['error']!==''&&!$fixture->writes,'stop before deployment');
        array_pop($fixture->items);
    }
    foreach([401,403,404,409,422] as $code){
        $fixture->status=$code;
        $run();
        must($job()['error']!==''&&!isset($job()['checks']['spaceshipRetry']),'permanent failure stops');
    }
    $fixture->status=429;
    $fixture->delay=660;
    $run();
    $schedule=$job()['checks']['spaceshipRetry'];
    must($schedule['attempt']===1&&$schedule['at']>=time()+659&&$job()['error']===''&&
        str_contains($job()['text'],'1/3'),'respect provider delay');
    $reads=$fixture->reads;
    $db->run('UPDATE website_pages_jobs SET checked=0 WHERE company_id=7');
    $run();
    $service->work();
    must($reads===$fixture->reads,'no early retry from UI or worker');
    $fixture->delay=0;
    $fixture->status=200;
    $fixture->delegated=false;
    $advanceClock();
    $service->work();
    must($job()['error']!==''&&!$fixture->writes,'provider changed during retry');
    $fixture->delegated=true;
    $fixture->status=408;
    $run();
    foreach([30,120,600] as $index=>$delay){
        $schedule=$job()['checks']['spaceshipRetry'];
        must($schedule['attempt']===$index+1&&$schedule['at']-$job()['checked']>=$delay-1,'bounded backoff');
        $advanceClock();
        $service->work();
    }
    must($job()['error']!==''&&!isset($job()['checks']['spaceshipRetry'])&&!$fixture->writes,'retry cap');
    $fixture->status=200;
    for($i=0;$i<4;$i++)$run();
    $fixture->queuedReads=[503];
    $run();
    must($job()['phase']==='attach'&&$job()['checks']['spaceshipRetry']['attempt']===1,'failed pre-attach read');
    $advanceClock();
    (new WebsiteOwnerDomain($db,$root,$fixture(...)))->work();
    must(!isset($job()['checks']['spaceshipRetry']),'retry state persisted and cleared after restart');
    must($view()['pages']['job']['phase']==='records','Pages deployed first');
    $fixture->delegated=false;
    $run();
    must(!$fixture->writes&&$view()['pages']['job']['error']!=='','late delegation change');
    $fixture->delegated=true;
    $fixture->lost=true;
    $run();
    must($fixture->writes===1&&$job()['error']===''&&$job()['checks']['spaceshipRetry']['attempt']===1,'partial write scheduled');
    $fixture->items[]=['type'=>'A','name'=>'_omnigo.www'];
    $advanceClock();
    $service->work();
    must($fixture->writes===1&&$job()['error']!=='','conflicting new record stops repair');
    array_pop($fixture->items);
    $fixture->lostAfterSave=true;
    $run();
    must($fixture->writes===2&&$job()['phase']==='records'&&$job()['error']==='','lost final response');
    $advanceClock();
    $service->work();
    must($job()['phase']==='dns'&&!isset($job()['checks']['spaceshipRetry']),'worker confirmed without duplicate write');
    must($fixture->writes===2&&count($fixture->items)===3&&$fixture->items[0]['type']==='MX','idempotent repair');
    $row=$db->one('SELECT * FROM website_owner_domains WHERE company_id=7');
    PagesNetwork::$txt='omnigo-site='.$row['token'];PagesNetwork::$host=$row['host'];PagesNetwork::$body=$row['proof'];
    PagesNetwork::$aliases=[$row['target']];
    $fixture->pages->domainStatus='active';
    $run();
    must($view()['domain']['active']&&$view()['entry']==='https://www.new-shop.example.org/admin/login','verified domain');
    $public=json_encode([$view(),$db->all('SELECT * FROM website_pages_connection'),$db->all('SELECT * FROM audit')],JSON_THROW_ON_ERROR);
    foreach(['key','secret'] as $attribute)must(!str_contains($public,$connect[$attribute]),'encrypted credentials');
    $service->configure($owner,7,$disconnect);
    must(!$view()['pages']['dnsConnected']&&$view()['pages']['connected']&&$view()['domain']['active'],'disconnect preserves deployment');
    echo "PASS Spaceship owner scope, DNS-only writes, existing sites, retries, mail and login URL\n";
}

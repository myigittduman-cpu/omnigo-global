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
        if($verb==='GET')return [$this->status,json_encode(['items'=>$this->items,'total'=>count($this->items)+(int)$this->partial],JSON_THROW_ON_ERROR)];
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
    $service->configure($owner,7,$connect);
    reject(fn()=>$service->configure($owner,7,$connect),409);
    $config=$view()['pages'];
    must($config['spaceshipConnected']&&$config['spaceshipChecked']&&$config['dnsConnected']&&!$config['cloudflareDnsConnected'],'Spaceship only');
    $input=['hostname'=>'new-shop.example.org','connection'=>$config['revision']];
    $launch=$service->quickStart($owner,7,$input);
    must(!empty($launch['login'])&&!isset($service->quickStart($owner,7,$input)['login']),'only one user');
    $run=fn()=>$service->advance($owner,7,['action'=>'pagesRetry','revision'=>$view()['domain']['revision']]);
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
    for($i=0;$i<5;$i++)$run();
    must($view()['pages']['job']['phase']==='records','Pages deployed first');
    $fixture->delegated=false;
    $run();
    must(!$fixture->writes&&$view()['pages']['job']['error']!=='','late delegation change');
    $fixture->delegated=true;
    $fixture->lost=true;
    $run();
    must($fixture->writes===1&&$view()['pages']['job']['error']!=='','partial write');
    $run();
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

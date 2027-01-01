<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);

final class DnsFixture
{
    public ?array $zone=null;
    public array $records=[];
    public bool $occupied=false;
    public bool $lost=false;
    public int $posts=0;
    public int $created=0;
    public function __construct(private string $account,private PagesFixture $pages){}
    public function __invoke(string $method,string $path,array|string|null $body,bool $jwt):array
    {
        if(str_starts_with($path,'/lookup/')){
            [,, $name,$type]=explode('/',$path);
            $answer=$this->occupied||$type==='NS'?[['name'=>$name,'type'=>1]]:[];
            return [200,json_encode(['Status'=>0,'Question'=>[['name'=>$name]],'Answer'=>$answer],JSON_THROW_ON_ERROR)];
        }
        if(!str_starts_with($path,'/zones'))return ($this->pages)($method,$path,$body,$jwt);
        must(!$jwt&&!in_array($method,['DELETE','PATCH','PUT'],true),'no DNS edits');
        $result=[];
        if(str_starts_with($path,'/zones?')){
            must(str_contains($path,'account.id='.$this->account),'account scope');
            $result=$this->zone?[$this->zone]:[];
        }elseif($path==='/zones'&&$method==='POST'){
            $post=json_decode($body,true,16,JSON_THROW_ON_ERROR);
            must($post['account']['id']===$this->account&&$post['type']==='full'&&!isset($post['plan']),'no paid plan');
            $this->created++;
            $result=$this->zone=$post+['id'=>bin2hex(random_bytes(16)),'status'=>'pending','name_servers'=>['first.ns.cloudflare.com','second.ns.cloudflare.com']];
        }elseif($this->zone&&str_starts_with($path,'/zones/'.$this->zone['id'])){
            if(!str_contains($path,'/dns_records'))$result=$this->zone;
            elseif($method==='GET'){
                parse_str(parse_url($path,PHP_URL_QUERY)??'',$params);
                $result=$this->records[$params['name']??'']??[];
            }else{
                $r=json_decode($body,true,16,JSON_THROW_ON_ERROR);
                must(!isset($this->records[$r['name']]),'never overwrite');
                must(in_array($r['type'],['TXT','CNAME'],true),'only two types');
                if($r['type']==='TXT')$r['content']='"'.$r['content'].'"';
                $this->records[$r['name']]=[$r];
                $this->posts++;
                if($this->lost){$this->lost=false;return [502,'{}'];}
                $result=$r;
            }
        }else throw new \RuntimeException('Unexpected zone path');
        return [200,json_encode(['success'=>true,'result'=>$result],JSON_THROW_ON_ERROR)];
    }
}

function checkManaged(Database $db,string $root,array $owner,array $manager,array $client,string $account,string $token):void
{
    $pages=new PagesFixture();
    $fixture=new DnsFixture($account,$pages);
    $service=new WebsiteOwnerDomain($db,$root,$fixture(...));
    $view=fn()=>$service->overview($owner,6);
    $connect=['action'=>'dnsConnect','connection'=>$view()['pages']['revision'],'token'=>bin2hex(random_bytes(25))];
    foreach([$manager,$client] as $other){
        reject(fn()=>$service->configure($other,6,$connect),403);
        reject(fn()=>$service->quickStart($other,6,[]),403);
    }
    reject(fn()=>$service->configure($owner,6,['token'=>$token]+$connect),400);
    $service->configure($owner,6,$connect);
    $data=$view();
    must($data['pages']['dnsConnected']&&!str_contains(json_encode([$data,$db->all('SELECT * FROM website_pages_connection')]),$connect['token']),'DNS encrypted');
    $fields=['hostname'=>'ornek.com.tr','connection'=>$data['pages']['revision']];
    reject(fn()=>$service->quickStart($owner,4,$fields),409);
    reject(fn()=>$service->quickStart($owner,6,['hostname'=>'www.fiestaankastre.com']+$fields),400);
    $launch=$service->quickStart($owner,6,$fields);
    must($launch['queued']&&!empty($launch['login']['username'])&&!empty($launch['login']['password']),'automatic login');
    must(!isset($service->quickStart($owner,6,$fields)['login']),'one time only');
    $data=$view();
    must($data['domain']['host']==='www.ornek.com.tr'&&$data['ready']&&$data['pages']['job']['phase']==='zone','queued');
    must(!str_contains(json_encode([$data,$db->all('SELECT * FROM audit')]),$launch['login']['password']),'private receipt');
    $run=fn()=>$service->advance($owner,6,['action'=>'pagesRetry','revision'=>$data['domain']['revision']]);
    $fixture->occupied=true;
    $run();
    must($view()['pages']['job']['error']!==''&&!$fixture->created&&!$fixture->posts,'respect existing site');
    $fixture->occupied=false;
    $run();$run();
    must($view()['pages']['job']['phase']==='nameservers'&&count($view()['pages']['job']['checks']['nameservers'])===2&&$fixture->created===1,'await NS once');
    $fixture->zone['status']='active';
    $fixture->zone['account']['id']=str_repeat('0',32);
    $run();
    must($view()['pages']['job']['error']!==''&&!$fixture->posts,'foreign zone');
    $fixture->zone['account']['id']=$account;
    foreach(['www.ornek.com.tr','*.ornek.com.tr','_omnigo.www.ornek.com.tr'] as $name){
        $fixture->records[$name]=[['name'=>$name,'type'=>'A','content'=>'192.0.2.1']];
        $run();
        must($view()['pages']['job']['error']!==''&&!$fixture->posts,'existing protected');
        unset($fixture->records[$name]);
    }
    $fixture->records['ornek.com.tr']=[['name'=>'ornek.com.tr','type'=>'MX','content'=>'mail.ornek.com.tr']];
    for($i=0;$i<5;$i++)$run();
    must($view()['pages']['job']['phase']==='records','deployment ready');
    $fixture->lost=true;
    $run();
    must($fixture->posts===1&&$view()['pages']['job']['error']!=='','lost DNS response');
    $run();
    must($fixture->posts===2&&$view()['pages']['job']['phase']==='dns'&&$fixture->records['ornek.com.tr'][0]['type']==='MX','resume and preserve mail');
    $row=$db->one('SELECT * FROM website_owner_domains WHERE company_id=6');
    PagesNetwork::$txt='omnigo-site='.$row['token'];PagesNetwork::$host=$row['host'];PagesNetwork::$body=$row['proof'];
    $pages->domainStatus='active';
    $run();
    must($view()['domain']['active']&&$view()['entry']==='https://www.ornek.com.tr/admin/login','new store active');
    $service->configure($owner,6,['action'=>'dnsDisconnect','connection'=>$view()['pages']['revision']]);
    must(!$view()['pages']['dnsConnected']&&$view()['pages']['connected'],'independent disconnect');
    echo "PASS automatic shop account, pending NS, existing sites, scoped credentials, DNS retry, mail and login\n";
}

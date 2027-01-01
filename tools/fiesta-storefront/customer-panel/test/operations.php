<?php
declare(strict_types=1);
namespace Omnigo;
if(PHP_SAPI!=='cli')exit(1);
final class PortalConfiguration{public static function load(string $file):array{return ['portals'=>['admin'=>'https://admin.example.test']];}}
final class WebsiteDnsProof
{
    public static bool $pass=false;
    public static function check(array $row):array{return ['route'=>true,'txt'=>true,'https'=>self::$pass];}
}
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
    foreach(['WebsitePagesApi','WebsitePagesAssets','WebsitePages','WebsiteOwnerAccess','WebsitePanelMember','WebsiteDomainLogin','WebsiteOwnerOperations','WebsiteOwnerDomain','WebsiteRecovery','WebsiteRecoveryArchive','WebsitePanel'] as $name){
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
    $access=new WebsiteOwnerDomain($db,$root);
    $recovery=new WebsiteRecovery($db,$root);
    $health=new SystemHealthActions($root);
    foreach([$manager,$client] as $other){
        reject(fn()=>$access->overview($other,5),403);
        reject(fn()=>$access->verify($other,5,[]),403);
        reject(fn()=>$access->package($other,5,[]),403);
        reject(fn()=>$recovery->queue($other,'backup',null),403);
        reject(fn()=>$recovery->overview($other,5),403);
        reject(fn()=>$health->enqueue('backup',$other,$db),403);
        reject(fn()=>$health->enqueue('restore',$other,$db),403);
    }
    $setup=['hostname'=>'www.sample.example.org','target'=>'sample-website.pages.dev','project'=>'new'];
    reject(fn()=>$access->prepare($owner,5,[...$setup,'hostname'=>'www.fiestaankastre.com']),409);
    reject(fn()=>$access->prepare($owner,5,[...$setup,'hostname'=>'portal.omnigoglobal.com']),400);
    reject(fn()=>$access->prepare($owner,5,[...$setup,'target'=>'http://127.0.0.1']),400);
    $access->prepare($owner,5,$setup);
    $domain=$access->overview($owner,5)['domain'];
    $project=$domain['project'];$request=['revision'=>$domain['revision']];
    reject(fn()=>$access->verify($owner,6,$request),409);
    must(!$access->verify($owner,5,$request)['connected']&&!WebsiteDomainLogin::loginUrl($db,5),'premature domain');
    if(isset($argv[3])){
        for($i=0;$i<6;$i++)must(copy($argv[3].'/website-panel-template-'.$i.'.b64',$root.'/website-panel-template-'.$i.'.b64'),'template');
        $package=$access->package($owner,5,$request);
        $data=base64_decode($package['data'],true);
        must(is_string($data)&&strlen($data)>10000,'package');
        if(isset($argv[4]))must(file_put_contents($argv[4],$data)===strlen($data),'zip');
    }
    WebsiteDnsProof::$pass=true;
    must($access->verify($owner,5,$request)['connected']&&WebsiteDomainLogin::loginUrl($db,5)==='https://www.sample.example.org/admin/login','verified binding');
    must(WebsitePanel::entryFor($db,5)==='shop-5'&&WebsitePanel::entryFor($db,4)==='fiesta','tenant labels');
    reject(fn()=>$access->prepare($owner,5,$setup),409);
    reject(fn()=>(new WebsiteDomains($db))->save(5,$project,$setup),403);
    $site=WebsiteModel::blank();$site['brand']='Recovered';
    $payload=json_encode($site,JSON_THROW_ON_ERROR);
    $db->run("UPDATE website_projects SET published_payload=payload,published_version=version WHERE company_id=5");
    $row=$db->one('SELECT * FROM website_projects WHERE company_id=5');
    $archived=[...$row,'payload'=>$payload];
    $records=[['type'=>'manifest','format'=>2,'tables'=>['website_projects','website_media'],'createdAt'=>gmdate('c')]];
    foreach(['website_projects','website_media'] as $table){
        $records[]=['type'=>'table','name'=>$table,'columns'=>array_column($db->all("PRAGMA table_info($table)"),'name')];
        if($table==='website_projects')$records[]=['type'=>'row','value'=>$archived];
        $records[]=['type'=>'tableEnd','count'=>$table==='website_projects'?1:0];
    }
    $key=random_bytes(32);file_put_contents($root.'/backup.key',$key);
    $name='portal-20270101-001500-aabbccdd.ogbackup';$path=$root.'/backups/'.$name;
    BackupStream::write($path,$key,$records);
    $registry=new Database(['dsn'=>'sqlite:'.$root.'/website-panel-members.sqlite']);
    WebsitePanelMember::install($registry);WebsiteRecoveryArchive::companion($root,$path,$key);$registry=null;
    reject(fn()=>$recovery->queue($owner,'restore','../'.$name),400);
    $recovery->queue($owner,'restore',$name);
    reject(fn()=>$recovery->queue($owner,'restore',$name),409);
    $recovery->work();
    $view=$recovery->overview($owner,5);
    must($view['job']['state']==='done'&&count($view['sites'])===1&&$view['workspace']['web'],'workspace');
    must(!$recovery->overview($owner,6)['sites'],'foreign data');
    $id=$view['workspace']['id'];
    $input=['snapshot'=>$id,'project'=>$project,'edition'=>'draft','confirm'=>'TASLAĞA AL','version'=>1];
    reject(fn()=>$recovery->site($owner,6,$input,false),404);
    reject(fn()=>$recovery->site($manager,5,$input,true),403);
    reject(fn()=>$recovery->site($owner,5,[...$input,'confirm'=>''],true),400);
    must($recovery->site($owner,5,$input,false)['site']['brand']==='Recovered','preview');
    $recovery->site($owner,5,$input,true);
    reject(fn()=>$recovery->site($owner,5,$input,true),409);
    $updated=$db->one('SELECT * FROM website_projects WHERE company_id=5');
    must($updated['published_payload']===$row['published_payload']&&$updated['published_version']===$row['published_version']&&$updated['domain']===$row['domain']&&json_decode($updated['payload'],true)['brand']==='Recovered','draft isolation');
    $recovery->close($owner,$id);$recovery->work();
    reject(fn()=>$recovery->site($owner,5,$input,false),409);
    must(is_file($path)&&!is_dir($root.'/website-recovery/snapshot-'.$id),'cleanup');
    file_put_contents($path,'x',FILE_APPEND);
    $recovery->queue($owner,'restore',$name);$recovery->work();
    must($recovery->overview($owner,5)['job']['state']==='failed','corruption rejection');
    echo "PASS owner-only, protected domains, DNS gating, encrypted archive, preview, draft isolation, stale writes, cleanup and corruption\n";
}catch(\Throwable $e){
    echo get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage()."\n";
    foreach(array_slice($e->getTrace(),0,4) as $item)echo basename($item['file']??'').':'.($item['line']??0)."\n";
    $failed=true;
}finally{if(is_dir($root))BackupFiles::removeStaging($root);}
if(isset($failed))exit(1);

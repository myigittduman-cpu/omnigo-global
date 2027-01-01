<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteRecovery
{
    private const NAME='/^portal-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.ogbackup$/D';
    private const ID='/^[a-f0-9]{32}$/D';
    private string $root;
    public function __construct(private Database $db,private string $storage)
    {
        $this->root=$storage.'/website-recovery';
    }

    private function locked(callable $action):mixed
    {
        if(is_link($this->root)||(!is_dir($this->root)&&!mkdir($this->root,0700)&&!is_dir($this->root)))throw new \RuntimeException('Recovery folder unavailable');
        $handle=fopen($this->root.'/lock','c');
        if(!$handle)throw new \RuntimeException('Recovery lock unavailable');
        try{
            if(!flock($handle,LOCK_EX))throw new \RuntimeException('Cannot lock recovery state');
            return $action();
        }finally{fclose($handle);}
    }

    private function state():array
    {
        $path=$this->root.'/status.json';
        if(!is_file($path))return [];
        $json=file_get_contents($path);
        if($json===false)throw new \RuntimeException('Status inaccessible');
        return json_decode($json,true,16,JSON_THROW_ON_ERROR);
    }

    private function write(array $data):void
    {
        $file=$this->root.'/status.json';
        if(file_put_contents($file.'.tmp',json_encode($data,JSON_THROW_ON_ERROR),LOCK_EX)===false||
            !chmod($file.'.tmp',0600)||!rename($file.'.tmp',$file))throw new \RuntimeException('Cannot publish recovery status');
    }

    private function source(mixed $file):string
    {
        if(!is_string($file)||!preg_match(self::NAME,$file))Http::fail(400,'Listeden geçerli bir arşiv seçin.');
        $path=$this->storage.'/backups/'.$file;
        if(is_link($path)||!is_file($path)||!is_readable($path)||!filesize($path))Http::fail(404,'Yedek bulunamadı. Listeyi yenileyin.');
        return $path;
    }

    public function overview(array $actor,int $company):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $archives=[];
        $paths=glob($this->storage.'/backups/*.ogbackup');
        if($paths===false)throw new \RuntimeException('Cannot list backups');
        rsort($paths,SORT_STRING);
        foreach($paths as $path){
            $name=basename($path);
            if(!preg_match(self::NAME,$name)||is_link($path)||!is_file($path))continue;
            $archives[]=['name'=>$name,'date'=>filemtime($path),'bytes'=>filesize($path),'web'=>is_file($path.'.web')];
        }
        $state=$this->state();
        $workspace=$state['workspace']??null;
        $sites=[];
        if($workspace&&$workspace['expires']<=time())$workspace=null;
        if($workspace&&$workspace['sites']){
            $copy=$this->copy($workspace['id']);
            $rows=$copy->all('SELECT project_key,payload,version,published_version,updated FROM website_projects WHERE company_id=?',[$company]);
            $current=array_column($this->db->all('SELECT project_key,version FROM website_projects WHERE company_id=?',[$company]),'version','project_key');
            foreach($rows as $row){
                $site=json_decode($row['payload'],true,48,JSON_THROW_ON_ERROR);
                $sites[]=['key'=>$row['project_key'],'brand'=>$site['brand']??'Site','updated'=>$row['updated'],
                    'version'=>(int)$row['version'],'published'=>$row['published_version']===null?null:(int)$row['published_version'],
                    'current'=>isset($current[$row['project_key']])?(int)$current[$row['project_key']]:null];
            }
        }
        return ['archives'=>$archives,'job'=>$state['job']??null,'workspace'=>$workspace,'sites'=>$sites];
    }

    public function queue(array $actor,string $kind,mixed $name):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        if(!in_array($kind,['backup','restore'],true))Http::fail(400,'İşlem seçin.');
        return $this->locked(function()use($actor,$kind,$name){
            $state=$this->state();
            if(in_array($state['job']['state']??null,['queued','running'],true))Http::fail(409,'Önce mevcut sunucu işleminin bitmesini bekleyin.');
            if($kind==='restore'&&($state['workspace']['expires']??0)>time())Http::fail(409,'Önce geçici kurtarma alanını kapatın. Yedek korunur.');
            if($kind==='backup'&&($state['lastBackup']??0)>time()-900)Http::fail(409,'Son manuel yedekten sonra 15 dakika bekleyin.');
            $path=$kind==='restore'?$this->source($name):null;
            $state['job']=['id'=>bin2hex(random_bytes(16)),'kind'=>$kind,'actor'=>(int)$actor['id'],'state'=>'queued',
                'source'=>$path?basename($path):null,'bytes'=>$path?filesize($path):null,'requested'=>time(),
                'message'=>'Sırada. Sunucu bakım görevi yaklaşık 15 dakikada bir çalışır.'];
            $this->write($state);
            return ['queued'=>true];
        });
    }

    private function directory(mixed $id):string
    {
        if(!is_string($id)||!preg_match(self::ID,$id))Http::fail(400,'Kurtarma alanı geçersiz.');
        $dir=$this->root.'/snapshot-'.$id;
        if(is_link($dir)||is_link($this->root))throw new \RuntimeException('Invalid recovery path');
        return $dir;
    }

    private function copy(string $id):Database
    {
        $path=$this->directory($id).'/portal.sqlite';
        if(!is_file($path)||is_link($path))Http::fail(409,'Geçici kopya bulunamadı. Listeyi yenileyin.');
        $copy=new Database(['dsn'=>'sqlite:'.$path]);
        $copy->pdo->exec('PRAGMA query_only=ON');
        return $copy;
    }

    public function close(array $actor,mixed $id):void
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->locked(function()use($id){
            $state=$this->state();
            if(!$id||($state['workspace']['id']??null)!==$id)Http::fail(409,'Geçici alan değişti.');
            $state['workspace']['expires']=time();
            $state['workspace']['closed']=true;
            $this->write($state);
        });
    }

    /** Serialized by the existing maintenance worker and an independent nonblocking lock. */
    public function work():void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException();
        if(!is_file($this->root.'/status.json'))return;
        $lock=fopen($this->root.'/worker.lock','c');
        if(!$lock)throw new \RuntimeException('Worker lock unavailable');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return;
            $job=$this->locked(function(){
                $state=$this->state();
                if(isset($state['workspace'])&&$state['workspace']['expires']<=time()){
                    $dir=$this->directory($state['workspace']['id']);
                    BackupFiles::removeStaging($dir);
                    if(is_dir($dir))throw new \RuntimeException('Workspace still exists');
                    unset($state['workspace']);$this->write($state);
                }
                if(($state['job']['state']??null)==='running'){
                    if($state['job']['kind']==='restore')BackupFiles::removeStaging($this->directory($state['job']['id']));
                    $state['job']['state']='failed';$state['job']['message']='Sunucu görevi kesildi. Tekrar deneyebilirsiniz.';
                    $this->write($state);return null;
                }
                if(($state['job']['state']??null)!=='queued')return null;
                $state['job']['state']='running';$state['job']['message']='Sunucu işlem yapıyor.';
                $this->write($state);
                return $state['job'];
            });
            if(!$job)return;
            $update=function(string $phase,string $status='running',?array $workspace=null)use($job){
                $this->locked(function()use($phase,$job,$status,$workspace){
                    $state=$this->state();
                    if(($state['job']['id']??null)!==$job['id'])throw new \RuntimeException('Job changed');
                    $state['job']['state']=$status;$state['job']['message']=$phase;$state['job']['updated']=time();
                    if($status==='done'&&$job['kind']==='backup')$state['lastBackup']=time();
                    if($workspace)$state['workspace']=$workspace;
                    $this->write($state);
                });
            };
            try{
                $owner=WebsitePanelMember::registry($this->db)?->one('SELECT user_id FROM website_panel_owner WHERE singleton=1');
                if(!$owner||(int)$owner['user_id']!==$job['actor']||!$this->db->one("SELECT u.id FROM users u LEFT JOIN account_controls c ON c.user_id=u.id LEFT JOIN account_profiles p ON p.user_id=u.id WHERE u.id=? AND u.role='admin' AND COALESCE(c.active,1)=1 AND p.deleted_at IS NULL",[$job['actor']]))throw new \RuntimeException('Owner unavailable');
                if($job['kind']==='backup'){
                    if(!SystemBackupJob::run($this->storage,fn()=>$this->db,$update))throw new \RuntimeException('Backup in progress');
                    $update('Şifreli yedek oluşturuldu ve doğrulandı.','done');
                }else{
                    $path=$this->source($job['source']);
                    if(filesize($path)!==$job['bytes'])throw new \RuntimeException('Archive changed');
                    $key=StorageKey::read($this->storage.'/backup.key');
                    $result=WebsiteRecoveryArchive::extract($path,$key,$this->directory($job['id']),$update);
                    $update('Geri yükleme tamamlandı. Canlı kayıtlar korunuyor.','done',
                        $result+['id'=>$job['id'],'expires'=>time()+86400,'source'=>$job['source']]);
                }
            }catch(\Throwable $error){
                error_log('Owner recovery failed '.get_class($error).' '.basename($error->getFile()).':'.$error->getLine());
                $update('İşlem tamamlanamadı. Arşiv bütünlüğünü, alanı ve sunucu görevini kontrol edin. Mevcut yedekler korundu.','failed');
            }
        }finally{fclose($lock);}
    }

    public function site(array $actor,int $company,array $input,bool $apply):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        return $this->locked(function()use($actor,$company,$input,$apply){
            $workspace=$this->state()['workspace']??null;
            if(!$workspace||!$workspace['sites']||($input['snapshot']??null)!==$workspace['id']||time()>=$workspace['expires'])Http::fail(409,'Kurtarma alanı değişti veya süresi doldu.');
            $copy=$this->copy($workspace['id']);
            $key=$input['project']??null;
            if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(400,'Site seçin.');
            $row=$copy->one('SELECT * FROM website_projects WHERE company_id=? AND project_key=?',[$company,$key])??Http::fail(404,'Bu mağazada site yok.');
            $source=match($input['edition']??null){'draft'=>'payload','published'=>'published_payload',default=>Http::fail(400,'Sürüm seçin.')};
            if(empty($row[$source]))Http::fail(409,'Bu sürüm bulunamadı.');
            $site=json_decode($row[$source],true,48,JSON_THROW_ON_ERROR);
            $assets=[];$media=[];
            foreach(array_unique(WebsiteModel::references($site)) as $ref){
                $image=$copy->one('SELECT payload FROM website_media WHERE project_key=? AND asset_key=?',[$key,$ref]);
                if(!$image)Http::fail(409,'Arşivde eksik görsel var. Taslak değiştirilmedi.');
                $encoded=json_decode($image['payload'],true,8,JSON_THROW_ON_ERROR)['bytes']??'';
                if(!is_string($encoded)||!hash_equals($ref,hash('sha256',$encoded))||base64_decode($encoded,true)===false)Http::fail(409,'Görsel doğrulanamadı.');
                $assets[$ref]=$image['payload'];$media[$ref]='data:image/webp;base64,'.$encoded;
            }
            if(!$apply)return ['key'=>$key,'site'=>$site,'media'=>$media,'checkoutMethods'=>[]];
            if(($input['confirm']??null)!=='TASLAĞA AL')Http::fail(400,'Taslak değişikliğini onaylayın.');
            $valid=WebsiteModel::validate($site);
            return $this->db->transaction(function()use($actor,$company,$input,$key,$valid,$assets){
                $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
                $live=$this->db->one('SELECT payload,version FROM website_projects WHERE project_key=? AND company_id=?'.$this->db->lock(),[$key,$company]);
                if(!$live||($input['version']??null)!==(int)$live['version'])Http::fail(409,'Güncel taslak değişti. Tekrar inceleyin.');
                $now=gmdate('c');
                $present=array_flip(array_column($this->db->all('SELECT asset_key FROM website_media WHERE project_key=?',[$key]),'asset_key'));
                $missing=array_diff_key($assets,$present);
                $bytes=(int)$this->db->one('SELECT SUM(LENGTH(payload)) n FROM website_media WHERE project_key=?',[$key])['n'];
                if($bytes+array_sum(array_map('strlen',$missing))>20000000)Http::fail(409,'Görsel alanı yetersiz. Taslak değiştirilmedi.');
                foreach($missing as $asset=>$payload)$this->db->run('INSERT INTO website_media(project_key,asset_key,payload,created) VALUES(?,?,?,?)',[$key,$asset,$payload,$now]);
                $this->db->run('UPDATE website_projects SET payload=?,version=version+1,updated=? WHERE project_key=? AND company_id=?',
                    [json_encode($valid,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$now,$key,$company]);
                WebsiteOwnerOperations::audit($this->db,$company,$actor,'Yedekteki site taslağa alındı',$key);
                return ['saved'=>true,'version'=>1+(int)$live['version']];
            });
        });
    }
}

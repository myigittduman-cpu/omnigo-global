<?php
declare(strict_types=1);
namespace Omnigo;

/** Global owner credential and revision-bound, resumable deployments. */
final class WebsitePages
{
    private const SCOPE='website-pages-v1';
    private const SPACESHIP_DELAYS=[30,120,600];
    private const TEXT=[
        'registration'=>'Spaceship tescili ve Omnigo Global kayıt sahipliği doğrulanıyor. Yeniden ödeme yapılmaz.',
        'delegation'=>'Tescil tamamlandı. Spaceship ad sunucularının yayımlanması bekleniyor.',
        'zone'=>'Alan adı ve mevcut www kayıtları kontrol ediliyor.',
        'nameservers'=>'Alan adı sağlayıcınızda ad sunucularını güncelleyin. Omnigo etkinleşmeyi bekliyor.',
        'records'=>'www ve sahiplik kayıtları DNS sağlayıcısına ekleniyor.',
        'create'=>'Yeni Pages projesi hazırlanıyor.',
        'upload'=>'Mağaza paketi Cloudflare’a yükleniyor.',
        'build'=>'Cloudflare yayını kontrol ediliyor.',
        'attach'=>'Alan adı Pages projesine ekleniyor.',
        'dns'=>'Paket yüklendi. DNS ve HTTPS doğrulaması bekleniyor.'
    ];

    public function __construct(private Database $db,private Database $registry,private string $storage,private ?\Closure $transport=null){}

    public static function install(Database $registry):void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException();
        $registry->run('CREATE TABLE IF NOT EXISTS website_pages_connection (
            singleton INTEGER PRIMARY KEY CHECK(singleton=1),account TEXT NOT NULL,secret TEXT NOT NULL,
            revision TEXT NOT NULL, actor_id INTEGER NOT NULL,updated INTEGER NOT NULL)');
        $registry->run('CREATE TABLE IF NOT EXISTS website_pages_jobs (
            company_id INTEGER PRIMARY KEY,revision TEXT NOT NULL UNIQUE,account TEXT NOT NULL,
            phase TEXT NOT NULL, remote_id TEXT, deployment TEXT, checked INTEGER NOT NULL DEFAULT 0,
            message TEXT NOT NULL DEFAULT \'\', checks TEXT NOT NULL DEFAULT \'{}\')');
    }

    public function locked(callable $fn):mixed
    {
        $lock=fopen($this->storage.'/website-pages.lock','c');
        if(!$lock)throw new \RuntimeException('Pages lock');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))Http::fail(409,'Başka bir kurulum işlemi sürüyor. Biraz sonra tekrar deneyin.');
            return $fn();
        }finally{fclose($lock);}
    }

    private function connection():?array
    {
        return $this->registry->one('SELECT * FROM website_pages_connection WHERE singleton=1');
    }

    public function job(int $company):?array
    {
        return $this->registry->one('SELECT * FROM website_pages_jobs WHERE company_id=?',[$company]);
    }

    private function credentials(array $config):array
    {
        return (new DeliveryCipher($this->storage.'/backup.key'))->open(0,self::SCOPE.':'.$config['account'],$config['secret']);
    }

    public function dnsConfiguration(array $actor,int $company,#[\SensitiveParameter] array $input):void
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->locked(function()use($actor,$company,$input){
            $config=$this->connection();
            if(!$config||($input['connection']??null)!==$config['revision'])Http::fail(409,'Pages hesabını yeniden kontrol edin.');
            $secret=$this->credentials($config);
            $spaceship=in_array($input['action'],['spaceshipConnect','spaceshipDisconnect'],true);
            $clear=in_array($input['action'],['spaceshipDisconnect','dnsDisconnect'],true);
            if($spaceship){
                if($this->registry->one('SELECT company_id FROM website_pages_jobs LIMIT 1'))
                    Http::fail(409,'Spaceship bağlantısını değiştirmeden önce devam eden kurulumu tamamlayın veya durdurun.');
                if($clear)unset($secret['spaceship']);
                else{
                    $key=is_string($input['key']??null)?trim($input['key']):'';
                    $password=is_string($input['secret']??null)?trim($input['secret']):'';
                    if(array_intersect([$key,$password],[$secret['token'],$secret['dnsToken']??'']))
                        Http::fail(400,'Cloudflare ve Spaceship için ayrı anahtarlar kullanın.');
                    $dns=new WebsiteSpaceshipDns($key,$password,$this->transport);
                    $probe=$input['probe']??'';
                    if($probe!=='')$dns->check(substr(WebsiteManagedDns::host($probe),4));
                    $secret['spaceship']=['key'=>$key,'secret'=>$password,'checked'=>$probe!==''];
                }
            }elseif($clear)unset($secret['dnsToken']);
            else{
                $token=is_string($input['token']??null)?trim($input['token']):'';
                if($token===$secret['token'])Http::fail(400,'Pages ve DNS için ayrı belirteçler kullanın.');
                (new WebsiteManagedDns($config['account'],$token,$this->transport))->check();
                $secret['dnsToken']=$token;
            }
            $sealed=(new DeliveryCipher($this->storage.'/backup.key'))->seal(0,self::SCOPE.':'.$config['account'],$secret);
            $changed=$this->registry->run('UPDATE website_pages_connection SET secret=?,revision=?,actor_id=?,updated=? WHERE singleton=1 AND revision=?',
                [$sealed,bin2hex(random_bytes(16)),$actor['id'],time(),$config['revision']]);
            if(!$changed->rowCount())Http::fail(409,'Pages bağlantısı değişti.');
            $provider=$spaceship?'Spaceship':'Cloudflare';
            WebsiteOwnerOperations::audit($this->db,$company,$actor,$provider.($clear?' DNS bağlantısı kaldırıldı':' DNS bağlantısı kaydedildi'),'dns');
        });
    }

    public function status(int $company):array
    {
        $config=$this->connection();
        $job=$this->job($company);
        $secret=$config?$this->credentials($config):[];
        $checks=$job?json_decode($job['checks'],true,8,JSON_THROW_ON_ERROR):[];
        $text=self::TEXT[$job['phase']??'']??'';
        if(isset($checks['spaceshipRetry'])){
            $text=sprintf('Spaceship bağlantısı bekleniyor. Otomatik deneme %d/%d için en erken saat %s (TSİ).',
                $checks['spaceshipRetry']['attempt'],count(self::SPACESHIP_DELAYS),
                gmdate('H:i:s',$checks['spaceshipRetry']['at']+10800));
        }
        return ['connected'=>(bool)$config,'dnsConnected'=>isset($secret['dnsToken'])||isset($secret['spaceship']),
            'cloudflareDnsConnected'=>isset($secret['dnsToken']),'spaceshipConnected'=>isset($secret['spaceship']),
            'spaceshipChecked'=>!empty($secret['spaceship']['checked']),'suffix'=>$config?substr($config['account'],-6):null,'revision'=>$config['revision']??null,
            'job'=>$job?['phase'=>$job['phase'],'error'=>$job['message'],'checked'=>(int)$job['checked'],
                'checks'=>$checks,'text'=>$text]:null];
    }

    public function configure(array $actor,int $company,#[\SensitiveParameter] array $input,bool $disconnect):void
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->locked(function()use($actor,$company,$input,$disconnect){
            $previous=$this->connection();
            if(($input['connection']??null)!==($previous['revision']??null))Http::fail(409,'Bağlantı ayarı değişti. Sayfayı yenileyin.');
            if($disconnect){
                $this->registry->run('DELETE FROM website_pages_connection WHERE singleton=1');
                WebsiteOwnerOperations::audit($this->db,$company,$actor,'Cloudflare Pages bağlantısı kaldırıldı','pages');
                return;
            }
            $account=is_string($input['account']??null)?strtolower(trim($input['account'])):'';
            $token=is_string($input['token']??null)?trim($input['token']):'';
            $api=new WebsitePagesApi($account,$token,$this->transport);
            if($this->registry->one('SELECT company_id FROM website_pages_jobs WHERE account<>? LIMIT 1',[$account]))
                Http::fail(409,'Devam eden kurulumlar için aynı Cloudflare hesabını kullanın.');
            $api->check();
            $values=$previous&&$previous['account']===$account?$this->credentials($previous):[];
            if(($values['dnsToken']??null)===$token)Http::fail(400,'Pages ve DNS için ayrı belirteçler kullanın.');
            $values['token']=$token;
            $secret=(new DeliveryCipher($this->storage.'/backup.key'))->seal(0,self::SCOPE.':'.$account,$values);
            $this->registry->run('INSERT OR REPLACE INTO website_pages_connection(singleton,account,secret,revision,actor_id,updated) VALUES(1,?,?,?,?,?)',
                [$account,$secret,bin2hex(random_bytes(16)),$actor['id'],time()]);
            WebsiteOwnerOperations::audit($this->db,$company,$actor,'Cloudflare Pages hesabı bağlandı','pages');
        });
    }

    public function queue(int $company,string $revision,mixed $expected,bool $managed=false,bool $registration=false):void
    {
        $config=$this->connection();
        if(!$config||$config['revision']!==$expected)Http::fail(409,'Cloudflare Pages bağlantısını kontrol edin.');
        $secret=$this->credentials($config);
        if($managed&&empty($secret['dnsToken'])&&empty($secret['spaceship']))Http::fail(409,'Önce DNS bağlantısını kurun.');
        $phase=$registration?'registration':($managed?'zone':'create');
        $this->registry->run('INSERT INTO website_pages_jobs(company_id,revision,account,phase,checks,message) VALUES(?,?,?,?,?,?)',
            [$company,$revision,$config['account'],$phase,$managed?'{"managed":true}':'{}',
                $registration?'Tescil isteği hazırlanıyor. Yeni ödeme başlatmayın.':'']);
    }

    public function pending():?int
    {
        $now=time();
        $jobs=$this->registry->run("SELECT j.company_id,j.checks FROM website_pages_jobs j JOIN website_pages_connection c ON c.account=j.account
            JOIN website_owner_domains d ON d.company_id=j.company_id AND d.revision=j.revision AND d.active=0
            JOIN website_panel_owner o ON o.singleton=1 AND o.user_id=d.actor_id
            WHERE j.message='' AND j.checked<? AND (j.phase<>'nameservers' OR j.checked<?) ORDER BY j.checked ASC",[$now-25,$now-180]);
        // A rate-limited domain must not hold up another customer's installation.
        foreach($jobs as $job){
            $state=json_decode($job['checks'],true,8,JSON_THROW_ON_ERROR);
            if(($state['spaceshipRetry']['at']??0)<=$now)return (int)$job['company_id'];
        }
        return null;
    }

    private function save(array $job):void
    {
        $saved=$this->registry->run('UPDATE website_pages_jobs SET phase=?,remote_id=?,deployment=?,checked=?,message=?,checks=? WHERE company_id=? AND revision=?',
            [$job['phase'],$job['remote_id'],$job['deployment'],time(),$job['message'],$job['checks'],$job['company_id'],$job['revision']]);
        if(!$saved->rowCount())Http::fail(409,'Kurulum kaydı değişti.');
    }

    private function validateProject(array $remote,string $name,array $job):void
    {
        if(($remote['name']??null)!==$name||($remote['subdomain']??null)!==$name.'.pages.dev'||!is_string($remote['id']??null)||
            $remote['id']===''||($job['remote_id']!==null&&$remote['id']!==$job['remote_id'])||!empty($remote['source'])||
            ($remote['production_branch']??null)!=='main')
            Http::fail(409,'Pages proje kimliği veya ayarları farklı. Mevcut yayına dokunulmadı.');
    }

    /** @return array{WebsitePagesApi,string,?WebsiteManagedDns,array} */
    private function client(array $job,array $row):array
    {
        $config=$this->connection();
        if(!$config||$config['account']!==$job['account'])Http::fail(409,'İlgili Pages hesabını yeniden bağlayın.');
        $secret=$this->credentials($config);
        $api=new WebsitePagesApi($config['account'],$secret['token'],$this->transport);
        $name='og-'.substr($row['revision'],0,24);
        if($row['target']!==$name.'.pages.dev')Http::fail(409,'Beklenmeyen proje adresi.');
        $state=json_decode($job['checks'],true,8,JSON_THROW_ON_ERROR);
        $dns=null;
        if(!empty($state['managed'])){
            $dns=new WebsiteManagedDns($config['account'],$secret['dnsToken']??null,$this->transport,$secret['spaceship']??null);
        }
        return [$api,$name,$dns,$state];
    }

    private function confirmedRoute(array $job,array $row):bool
    {
        [$api,$name]=$this->client($job,$row);
        $project=$api->project($name);
        $this->validateProject($project,$name,$job);
        if(empty($job['remote_id'])||empty($job['deployment'])||
            ($project['canonical_deployment']['id']??null)!==$job['deployment'])
            Http::fail(409,'Üretim yayını değişti. Pages projesini kontrol edin.');
        return $api->domainActive($name,$row['host']);
    }

    private function advance(array &$job,array $row,\Closure $package):void
    {
        [$api,$name,$dns,$state]=$this->client($job,$row);
        if($job['phase']==='delegation'){
            if(!$dns)Http::fail(409,'Spaceship DNS bağlantısını kontrol edin.');
            if(!$dns->usesSpaceship(substr($row['host'],4))){
                if(time()-(int)$row['created']>86400)Http::fail(409,'Spaceship ad sunucularını kontrol edin.');
                return;
            }
            $job['phase']='zone';
            return;
        }
        if(in_array($job['phase'],['zone','nameservers'],true)){
            if(!$dns)Http::fail(409,'DNS ayarlarını kontrol edin.');
            $state=$dns->prepare($row,$state);
            $job['checks']=json_encode($state,JSON_THROW_ON_ERROR);
            $job['phase']=$state['nameservers']?'nameservers':'create';
            return;
        }
        if($job['phase']==='create'){
            // Never adopt an existing project, even on a name conflict or after a lost response.
            $remote=$api->create($name);
            $this->validateProject($remote,$name,$job);
            $job['remote_id']=$remote['id'];
            $job['phase']='upload';
            return;
        }
        $remote=$api->project($name);
        $this->validateProject($remote,$name,$job);
        $latest=$remote['latest_deployment']??$remote['canonical_deployment']??null;
        if($job['phase']==='upload'){
            $marker='Omnigo '.substr(hash('sha256',$row['proof']),0,24);
            if($latest){
                if(($latest['deployment_trigger']['metadata']['commit_message']??null)!==$marker)
                    Http::fail(409,'Projede farklı bir yayın var. Üzerine yazılmadı.');
                $failed=in_array($latest['latest_stage']['status']??null,['failure','skipped','canceled'],true);
                $result=$failed&&$job['deployment']===$latest['id']?$api->deploy($name,$marker,$package()):$latest;
            }else{
                if(!empty($remote['canonical_deployment']))Http::fail(409,'Projede mevcut bir yayın var.');
                $result=$api->deploy($name,$marker,$package());
            }
            if(!is_string($result['id']??null)||$result['id']==='')Http::fail(502,'Yayın numarası alınamadı.');
            $job['deployment']=$result['id'];
            $job['phase']='build';
            return;
        }
        if($latest&&($latest['id']??null)!==$job['deployment'])Http::fail(409,'Pages yayını değişti. Kurulum durduruldu.');
        if($job['phase']==='build'){
            $result=$api->deployment($name,$job['deployment']);
            if(($result['id']??null)!==$job['deployment']||($result['environment']??null)!=='production')
                Http::fail(409,'Cloudflare üretim yayını doğrulanamadı.');
            $stage=$result['latest_stage']??[];
            if(in_array($stage['status']??null,['failure','canceled','skipped'],true)){
                $job['phase']='upload';
                Http::fail(502,'Cloudflare yayını başarısız oldu. Mağaza paketi yeniden yüklenebilir.');
            }
            if(($stage['name']??null)==='deploy'&&($stage['status']??null)==='success')$job['phase']='attach';
            return;
        }
        if($job['phase']==='records'){
            if(!$dns||($remote['canonical_deployment']['id']??null)!==$job['deployment'])
                Http::fail(409,'Pages yayını doğrulanamadı.');
            $dns->records($row,$state,true);
            $job['phase']='dns';
            return;
        }
        if($job['phase']==='attach'&&empty($remote['canonical_deployment']))return;
        if($job['phase']!=='attach'||($remote['canonical_deployment']['id']??null)!==$job['deployment'])
            Http::fail(409,'Üretim yayını değişti. Pages projesini kontrol edin.');
        $dns?->records($row,$state,false);
        $api->attach($name,$row['host']);
        $job['phase']=$dns?'records':'dns';
    }

    public function step(array $row,array $job,\Closure $package,\Closure $verify,bool $retry):bool
    {
        if($job['revision']!==$row['revision']||$row['active'])Http::fail(409,'Alan adı kaydı değişti.');
        if(!$retry&&$job['message']!=='')return false;
        if(!$retry&&time()-(int)$job['checked']<match($job['phase']){'dns'=>25,'nameservers'=>180,default=>1})return false;
        $state=json_decode($job['checks'],true,8,JSON_THROW_ON_ERROR);
        $schedule=$state['spaceshipRetry']??null;
        if($schedule!==null){
            if(time()<$schedule['at'])return false;
            unset($state['spaceshipRetry']);
            $job['checks']=json_encode($state,JSON_THROW_ON_ERROR);
        }
        $job['message']='';
        try{
            if($job['phase']==='registration'){
                $purchase=new WebsiteDomainPurchase($this->db,$this->storage,$this->transport);
                if($purchase->progress($row)){
                    $job['phase']='delegation';
                    $state['provider']='spaceship';
                    $job['checks']=json_encode($state,JSON_THROW_ON_ERROR);
                }
            }elseif($job['phase']==='dns'){
                $checks=$verify(fn():bool=>$this->confirmedRoute($job,$row));
                if($checks['connected'])return true;
                $job['checks']=json_encode($checks+json_decode($job['checks'],true,8,JSON_THROW_ON_ERROR),JSON_THROW_ON_ERROR);
            }else $this->advance($job,$row,$package);
        }catch(HttpError $error){
            $failure=$error->getPrevious();
            if($failure instanceof SpaceshipBackoff&&!empty($state['managed'])&&
                in_array($job['phase'],['zone','nameservers','attach','records'],true)){
                $attempt=$schedule['attempt']??0;
                $delay=self::SPACESHIP_DELAYS[$attempt]??null;
                // Keep the provider pinned across an interrupted first preflight.
                $state['provider']='spaceship';
                if($delay!==null&&$failure->seconds<=86400){
                    $state['spaceshipRetry']=['attempt'=>$attempt+1,'at'=>time()+max($delay,$failure->seconds)];
                }else{
                    $job['message']=$delay===null
                        ?'Spaceship bağlantısı üç otomatik denemeden sonra kurulamadı. Bağlantıyı kontrol edip yeniden deneyin.'
                        :'Spaceship bir günden uzun bekleme süresi istedi. Kurulum durduruldu.';
                }
                $job['checks']=json_encode($state,JSON_THROW_ON_ERROR);
            }else $job['message']=$error->getMessage();
        }
        catch(\Throwable $error){
            error_log('Pages operation failed '.get_class($error).' '.basename($error->getFile()).':'.$error->getLine());
            $job['message']='Kurulum tamamlanamadı. Paketi ve bağlantıyı kontrol edip yeniden deneyin.';
        }
        $this->save($job);
        return false;
    }
}

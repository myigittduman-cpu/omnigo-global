<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteOwnerDomain
{
    private Database $registry;
    private WebsitePages $pages;
    public function __construct(private Database $db,private string $storage,?\Closure $transport=null)
    {
        $this->registry=WebsitePanelMember::registry($db)??Http::fail(503,'Web erişim kaydı açılamadı.');
        $this->pages=new WebsitePages($db,$this->registry,$storage,$transport);
    }

    public static function install(Database $registry):void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException();
        WebsitePages::install($registry);
        $registry->run('CREATE TABLE IF NOT EXISTS website_owner_domains (
            company_id INTEGER PRIMARY KEY, project TEXT NOT NULL UNIQUE, host TEXT NOT NULL UNIQUE, store TEXT NOT NULL UNIQUE,
            target TEXT NOT NULL UNIQUE, token TEXT NOT NULL, proof TEXT NOT NULL, revision TEXT NOT NULL,
            active INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, checked INTEGER, actor_id INTEGER NOT NULL)');
    }

    public static function binding(Database $db,int $company):?array
    {
        $record=WebsitePanelMember::registry($db)?->one('SELECT host,store,project FROM website_owner_domains WHERE company_id=? AND active=1',[$company]);
        if(!$record||!$db->one('SELECT project_key FROM website_projects WHERE company_id=? AND project_key=? AND domain=?',[$company,$record['project'],$record['host']]))return null;
        return ['host'=>$record['host'],'store'=>$record['store']];
    }

    private function row(int $company):?array
    {
        return $this->registry->one('SELECT * FROM website_owner_domains WHERE company_id=?',[$company]);
    }

    private function request(int $company,array $input):array
    {
        $row=$this->row($company);
        if(!$row||($input['revision']??null)!==$row['revision'])Http::fail(409,'Alan adı kaydı değişti. Yeniden açın.');
        return $row;
    }

    private function store(int $company):array
    {
        $companyRow=$this->db->one('SELECT name FROM companies WHERE id=?',[$company])??Http::fail(404,'Mağaza bulunamadı.');
        $profile=$this->db->one('SELECT payload FROM company_profiles WHERE company_id=?',[$company]);
        $id=(int)(json_decode($profile['payload']??'{}',true,32,JSON_THROW_ON_ERROR)['websiteAccountId']??0);
        $active=$id&&$this->db->one("SELECT u.id FROM users u LEFT JOIN account_controls c ON c.user_id=u.id LEFT JOIN account_profiles p ON p.user_id=u.id
            WHERE u.id=? AND u.company_id=? AND u.role='client' AND COALESCE(c.active,1)=1 AND p.deleted_at IS NULL",[$id,$company]);
        return ['name'=>$companyRow['name'],'ready'=>(bool)$active];
    }

    public function overview(array $actor,int $company):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $shop=$this->store($company);
        $fixed=WebsiteDomainLogin::registration($company);
        $projects=[];
        foreach($this->db->all('SELECT payload,project_key,domain,published_version FROM website_projects WHERE company_id=? ORDER BY updated DESC',[$company]) as $row){
            $projects[]=['key'=>$row['project_key'],'brand'=>json_decode($row['payload'],true,48,JSON_THROW_ON_ERROR)['brand']??'Yeni site',
                'domain'=>$row['domain'],'published'=>$row['published_version']!==null];
        }
        $current=$this->row($company);
        return $shop+['pages'=>$this->pages->status($company),'company'=>$company,'fixed'=>$fixed['host']??null,'projects'=>$projects,'entry'=>WebsiteDomainLogin::loginUrl($this->db,$company),
            'domain'=>$current?['host'=>$current['host'],'target'=>$current['target'],'project'=>$current['project'],'active'=>(bool)$current['active'],
                'txtName'=>'_omnigo.'.$current['host'],'txtValue'=>'omnigo-site='.$current['token'],'revision'=>$current['revision']]:null];
    }

    public function configure(array $actor,int $company,#[\SensitiveParameter] array $input):void
    {
        if(in_array($input['action']??null,['dnsConnect','dnsDisconnect','spaceshipConnect','spaceshipDisconnect'],true)){
            $this->pages->dnsConfiguration($actor,$company,$input);
            return;
        }
        $this->pages->configure($actor,$company,$input,$input['action']==='pagesDisconnect');
    }

    public function quickStart(array $actor,int $company,array $input,bool $registration=false):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $host=WebsiteManagedDns::host($input['hostname']??null);
        if(WebsiteDomainLogin::reserved($company,$host,'shop-'.$company))Http::fail(409,'Mevcut bağlantı korunuyor.');
        $status=$this->pages->status($company);
        if(!$status['dnsConnected']||$status['revision']!==($input['connection']??null))
            Http::fail(409,'Web erişimi bölümündeki DNS bağlantısını kontrol edin.');
        $existing=$this->row($company);
        if($existing&&$existing['host']===$host&&$existing['actor_id']==$actor['id'])return ['queued'=>true];
        if($existing||$this->db->one('SELECT project_key FROM website_projects WHERE company_id=? OR domain=?',[$company,$host])||
            $this->registry->one('SELECT company_id FROM website_owner_domains WHERE host=?',[$host]))
            Http::fail(409,'Mevcut site veya alan adı korunuyor. Web erişiminden kontrol edin.');
        $shop=$this->store($company);
        $result=['queued'=>true];
        if(!$shop['ready']){
            $name=mb_substr($shop['name'],0,96);
            $username='magaza'.$company.'.web';
            $password=StoreAccountCredentials::suggestion($this->db,$company)['password'];
            (new WebsiteOwnerAccess($this->db))->change($actor,$company,[
                'action'=>'primary','username'=>$username,'email'=>$username.'@web.invalid','name'=>$name,'password'=>$password
            ]);
            $result['login']=compact('username','password');
        }
        $this->prepare($actor,$company,['hostname'=>$host,'project'=>'new','connection'=>$status['revision'],'managed'=>true,
            'registration'=>$registration],true);
        return $result;
    }

    public function prepare(array $actor,int $company,array $input,bool $automatic=false):void
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->pages->locked(function()use($actor,$company,$input,$automatic){
            if($this->pages->job($company))Http::fail(409,'Önce mevcut kurulumu tamamlayın veya durdurun.');
            if($automatic){
                $status=$this->pages->status($company);
                if(($input['managed']??false)===true){
                    if(!$status['dnsConnected'])Http::fail(409,'DNS bağlantısını kontrol edin.');
                    $input['hostname']=WebsiteManagedDns::host($input['hostname']??null);
                }
                if(!$status['connected']||$status['revision']!==($input['connection']??null))
                    Http::fail(409,'Önce Cloudflare Pages hesabını bağlayın.');
            }
            $this->prepareDomain($actor,$company,$input,$automatic);
        });
    }

    private function prepareDomain(array $actor,int $company,array $input,bool $automatic):void
    {
        $shop=$this->store($company);
        if(!$shop['ready'])Http::fail(409,'Önce aktif bir ana web hesabı oluşturun.');
        $host=WebsiteDomains::hostname($input['hostname']??null);
        if(substr_count($host,'.')<2||str_ends_with($host,'.pages.dev')||str_ends_with($host,'.workers.dev')||strlen($host)>244)
            Http::fail(400,'www.magazaniz.com gibi bir alt alan adı girin.');
        $code='shop-'.$company;
        if(WebsiteDomainLogin::reserved($company,$host,$code))Http::fail(409,'Bu mağazanın veya adresin mevcut bağlantısı korunuyor.');
        $existing=$this->row($company);
        if($existing&&($existing['active']||($input['revision']??null)!==$existing['revision']))Http::fail(409,'Önce mevcut kaydı kontrol edin.');
        $revision=bin2hex(random_bytes(16));
        $target=$automatic?'og-'.substr($revision,0,24).'.pages.dev':strtolower(trim(Validation::text($input['target']??null,'Pages adresi',85)));
        if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,56}[a-z0-9])?\.pages\.dev$/D',$target))Http::fail(400,'Projenizin proje-adi.pages.dev adresini girin.');
        $key=$input['project']??null;
        if(!is_string($key))Http::fail(400,'Site seçin.');
        $projects=new WebsiteProjects($this->db);
        if($key==='new'){
            if($existing||$this->db->one('SELECT project_key FROM website_projects WHERE company_id=?',[$company]))Http::fail(409,'Mevcut site taslağını seçin.');
            $key=$projects->create($company,$actor)['key'];
        }
        $project=$projects->row($company,$key);
        if(!empty($project['domain'])||$this->db->one('SELECT project_key FROM website_projects WHERE domain=?',[$host]))Http::fail(409,'Mevcut bir site bağlantısı değiştirilemez.');
        $params=[$key,$host,$code,$target,bin2hex(random_bytes(24)),bin2hex(random_bytes(32)),$revision,time(),(int)$actor['id'],$company];
        try{
            $this->registry->transaction(function()use($existing,$params,$automatic,$company,$revision,$input){
              if($existing){
                $updated=$this->registry->run('UPDATE website_owner_domains SET project=?,host=?,store=?,target=?,token=?,proof=?,revision=?,created=?,actor_id=? WHERE company_id=? AND active=0 AND revision=?',[...$params,$existing['revision']]);
                if(!$updated->rowCount())Http::fail(409,'Alan adı kaydı değişti.');
              }else{
                $this->registry->run('INSERT INTO website_owner_domains(project,host,store,target,token,proof,revision,created,actor_id,company_id) VALUES(?,?,?,?,?,?,?,?,?,?)',$params);
              }
              if($automatic)$this->pages->queue($company,$revision,$input['connection'],($input['managed']??false)===true,
                  ($input['registration']??false)===true);
            });
        }catch(\PDOException $error){
            if((string)$error->getCode()==='23000')Http::fail(409,'Adres veya proje başka bir kayıtta kullanılıyor.');
            throw $error;
        }
    }

    public function package(array $actor,int $company,array $input):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $row=$this->request($company,$input);
        return $this->build($company,$row,false);
    }

    private function build(int $company,array $row,bool $upload):array
    {
        $shop=$this->store($company);
        $template=$this->storage.'/website-panel-template';
        $bytes='';
        for($i=0;$i<6;$i++){
            $file=$template.'-'.$i.'.b64';
            if(!is_file($file)||is_link($file)||($part=file_get_contents($file))===false)throw new \RuntimeException('Missing deployment template');
            $bytes.=$part;
        }
        $raw=base64_decode($bytes,true);
        if(!$raw||!hash_equals('b0733b23a061a749e0e80e9fc85bdefbd0a8bbd4a8d6069ddf27c14a7b226c84',hash('sha256',$raw)))throw new \RuntimeException('Template changed');
        $tmp=tempnam($this->storage,'pages-');
        if(!$tmp)throw new \RuntimeException('Cannot stage package');
        try{
            if(file_put_contents($tmp,$raw)!==strlen($raw))throw new \RuntimeException('Cannot write package');
            $zip=new \ZipArchive();
            if($zip->open($tmp)!==true)throw new \RuntimeException('Invalid package');
            try{
                $data=['company'=>$company,'store'=>$row['store'],'host'=>$row['host'],'label'=>htmlspecialchars($shop['name'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')];
                if($upload)$data['pagesHost']=$row['target'];
                $config=['project'=>$row['project'],'proof'=>$row['proof']];
                $replace=static function(string $name,array $changes)use($zip){
                    $source=$zip->getFromName($name);
                    if($source===false)throw new \RuntimeException('Missing resource');
                    foreach($changes as $from=>$to){
                        $source=str_replace((string)$from,(string)$to,$source,$count);
                        if($count!==1)throw new \RuntimeException('Package mismatch');
                    }
                    if(!$zip->addFromString($name,$source))throw new \RuntimeException('Package update failed');
                };
                $replace('_worker.js',['__OG_SITE__'=>json_encode($data,JSON_THROW_ON_ERROR|JSON_HEX_TAG),'__OG_CONFIG__'=>json_encode($config,JSON_THROW_ON_ERROR)]);
                $replace('index.html',['__OG_PROJECT__'=>$row['project']]);
                $index=$zip->locateName('panel-navigation.js',\ZipArchive::FL_NODIR);
                if($index===false)throw new \RuntimeException('Missing navigation');
                $replace($zip->getNameIndex($index),['companyId=987654321'=>'companyId='.$company]);
            }finally{if(!$zip->close())throw new \RuntimeException('Cannot finalize archive');}
            if($upload)return WebsitePagesAssets::read($this->storage,$tmp);
            $result=file_get_contents($tmp);
            if($result===false)throw new \RuntimeException('Cannot read package');
            return ['file'=>$row['host'].'.zip','data'=>base64_encode($result)];
        }finally{if(is_file($tmp))unlink($tmp);}
    }

    public function verify(array $actor,int $company,array $input):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $row=$this->request($company,$input);
        if($this->pages->job($company))Http::fail(409,'Otomatik kurulumun doğrulama adımını kullanın.');
        return $this->bind($actor,$company,$row);
    }

    private function bind(array $actor,int $company,array $row,?\Closure $confirmPages=null):array
    {
        $checks=WebsiteDnsProof::check($row,$confirmPages);
        if(!$checks['txt']||!$checks['https']||!$checks['route']||$row['active'])return $checks+['connected'=>(bool)$row['active']];
        if(!$this->store($company)['ready']||WebsiteDomainLogin::reserved($company,$row['host'],$row['store']))Http::fail(409,'Ana hesap veya kayıt değişti.');
        $this->registry->transaction(function()use($row,$actor,$company){
            $result=$this->registry->run('UPDATE website_owner_domains SET active=1,checked=?,actor_id=? WHERE company_id=? AND active=0 AND revision=?',
                [time(),$actor['id'],$company,$row['revision']]);
            if(!$result->rowCount())Http::fail(409,'Bağlantı değişti. Listeyi yenileyin.');
            $this->registry->run('DELETE FROM website_pages_jobs WHERE company_id=? AND revision=?',[$company,$row['revision']]);
            $bind=function()use($row,$actor,$company){
                $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
                $project=(new WebsiteProjects($this->db))->row($company,$row['project']);
                if(!empty($project['domain'])&&$project['domain']!==$row['host'])Http::fail(409,'Proje başka bir alana bağlı.');
                $this->db->run('UPDATE website_projects SET domain=? WHERE project_key=? AND company_id=?',[$row['host'],$row['project'],$company]);
                WebsiteOwnerOperations::audit($this->db,$company,$actor,'Alan adı doğrulandı ve bağlandı',$row['project']);
            };
            if($this->registry===$this->db)$bind();else $this->db->transaction($bind);
        });
        return $checks+['connected'=>true];
    }

    public function advance(array $actor,int $company,array $input):void
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->pages->locked(function()use($actor,$company,$input){
            $row=$this->request($company,$input);
            if($row['active'])return;
            if($input['action']==='pagesStop'){
                $this->registry->transaction(function()use($company,$row){
                    $removed=$this->registry->run('DELETE FROM website_pages_jobs WHERE company_id=? AND revision=?',[$company,$row['revision']]);
                    if(!$removed->rowCount())Http::fail(409,'Kurulum değişti.');
                    $this->registry->run('DELETE FROM website_owner_domains WHERE company_id=? AND revision=? AND active=0',[$company,$row['revision']]);
                });
                WebsiteOwnerOperations::audit($this->db,$company,$actor,'Pages kurulumu durduruldu',$row['project']);
                return;
            }
            $this->process($actor,$company,$row,$input['action']==='pagesRetry');
        });
    }

    private function process(array $actor,int $company,array $row,bool $retry):void
    {
        $job=$this->pages->job($company);
        if(!$job||$row['active']||(int)$row['actor_id']!==(int)$actor['id'])Http::fail(409,'Kurulum kaydı bulunamadı.');
        if(!$this->pages->status($company)['connected'])Http::fail(409,'Cloudflare Pages hesabını yeniden bağlayın.');
        $site=(new WebsiteProjects($this->db))->row($company,$row['project']);
        if(!empty($site['domain'])||!$this->store($company)['ready']||WebsiteDomainLogin::reserved($company,$row['host'],$row['store']))
            Http::fail(409,'Ana hesap veya alan adı değişti. Kurulum durduruldu.');
        $this->pages->step($row,$job,fn()=>$this->build($company,$row,true),fn(\Closure $confirm)=>$this->bind($actor,$company,$row,$confirm),$retry);
    }

    public function work():void
    {
        if(PHP_SAPI!=='cli')throw new \LogicException();
        // Select under the same lock used by the minute worker, maintenance and panel.
        $this->pages->locked(function(){
            $company=$this->pages->pending();
            if(!$company)return;
            $row=$this->row($company);
            $pin=$this->registry->one('SELECT user_id FROM website_panel_owner WHERE singleton=1');
            if(!$row||!$pin||(int)$pin['user_id']!==(int)$row['actor_id'])return;
            $actor=$this->db->one("SELECT u.id,u.role FROM users u LEFT JOIN account_controls c ON u.id=c.user_id
                LEFT JOIN account_profiles p ON u.id=p.user_id WHERE u.id=? AND u.role='admin' AND COALESCE(c.active,1)=1 AND p.deleted_at IS NULL",[$pin['user_id']]);
            if(!$actor)return;
            try{$this->process($actor,$company,$row,false);}
            catch(HttpError){
                $this->registry->run("UPDATE website_pages_jobs SET message=?,checked=? WHERE company_id=? AND revision=?",
                    ['Mağaza hesabını ve site bağlantısını kontrol edip yeniden deneyin.',time(),$company,$row['revision']]);
            }
        });
    }
}

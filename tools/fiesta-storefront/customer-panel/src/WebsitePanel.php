<?php
declare(strict_types=1);
namespace Omnigo;

/** Dedicated site customers authenticate without creating a portal session. */
final class WebsitePanel
{
    private const COOKIE='og_shop_console';
    private const PREFIX='/api/website-session/panel/';
    private const DENIED='Web sitesi hesabı veya şifresi doğrulanamadı.';

    public function __construct(private Database $db,private Security $security,private array $config){}

    private function accountHash(?array $user):?string
    {
        if(!$user||$user['role']!=='client'||!$this->security->active((int)$user['id']))return null;
        $company=(int)$user['company_id'];
        if($company<1||!WebsiteAccess::available($this->db,$company,true))return null;
        if(WebsiteSession::isSiteOnlyAccount($user)){
            if(!WebsitePortalAvailability::companyAllowed($company))return null;
            $path=dirname(__DIR__).'/storage/website-credential-client-'.$company.'.json';
            if(!is_file($path))return null;
            try{
                $raw=file_get_contents($path);
                if($raw===false)return null;
                $record=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
                return ($record['userId']??null)===(int)$user['id']&&is_string($record['hash']??null)?$record['hash']:null;
            }catch(\Throwable $e){error_log('Website credential unavailable');return null;}
        }
        if(!WebsiteAccountScope::matches($this->db,$user)||CustomerInitialPassword::required($this->db,$user))return null;
        return $user['password'];
    }

    private function cookie(string $value,int $expiry):void
    {
        setcookie(self::COOKIE,$value,['expires'=>$expiry,'path'=>self::PREFIX,
            'secure'=>str_starts_with($this->config['origin'],'https://'),'httponly'=>true,'samesite'=>'Strict']);
    }

    /** Resolve only from the project owner's company, never from the site title. */
    public static function entryFor(Database $db,int $company):?string
    {
        if($company!==4)return WebsiteDomainLogin::registration($company,$db)['store']??null;
        $name=$db->one('SELECT name FROM companies WHERE id=?',[$company])['name']??'';
        $name=mb_strtoupper(trim(str_replace(['İ','ı'],'I',$name)),'UTF-8');
        return match ($name) {
            'FIESTA ANKASTRE'=>'fiesta',
            default=>null,
        };
    }

    private function entry(int $company):?string
    {
        $entry=self::entryFor($this->db,$company);
        if(isset($_GET['store'])&&$_GET['store']!==$entry)Http::fail(401,self::DENIED);
        return $entry;
    }

    private function authenticate(array $body):array
    {
        $attempt=hash('sha256','website-panel:'.($_SERVER['REMOTE_ADDR']??'local'));
        $this->security->consumeAttempt($attempt);
        $identity=Validation::text($body['identifier']??null,'Kullanıcı adı',200);
        $password=$body['password']??null;
        if(!is_string($password)||$password===''||strlen($password)>128)Http::fail(401,self::DENIED);
        $user=LoginIdentity::find($this->db,'auto',$identity);
        $member=$user?null:WebsitePanelMember::byName($this->db,$identity);
        if($member)$user=$this->db->one('SELECT * FROM users WHERE id=? AND company_id=?',[$member['owner_id'],$member['company_id']]);
        $hash=$this->accountHash($user);
        if(!$hash||!Security::verifyPassword($password,$member['password_hash']??$hash))Http::fail(401,self::DENIED);
        $hash=WebsitePanelMember::storeKey($this->db,(int)$user['company_id'],$hash);
        if($member)$hash=WebsitePanelMember::sessionKey($user,$hash,$member);
        if((new AdminMfaStore($this->db,$this->config))->enabled($user))Http::fail(403,'Ek doğrulama gerekiyor.');
        $id=(int)$user['id'];
        $company=(int)$user['company_id'];
        $this->entry($company);
        $secret=bin2hex(random_bytes(32));
        $csrf=bin2hex(random_bytes(32));
        $token=hash_hmac('sha256',"panel:$company:$id:$secret",$hash);
        $expiry=time()+14400;
        $this->db->run('DELETE FROM website_sessions WHERE expires<=?',[time()]);
        $this->db->run('INSERT INTO website_sessions(token,user_id,csrf,expires) VALUES(?,?,?,?)',[$token,$id,$csrf,$expiry]);
        // A shared storefront proxy must not exhaust the failure budget with successful logins.
        $this->db->run('UPDATE login_attempts SET attempt_count=attempt_count-1 WHERE attempt_key=? AND attempt_count>0',[$attempt]);
        $this->cookie($id.'.'.$secret.($member?'.'.$member['member_id']:''),$expiry);
        return ['company'=>$company,'csrf'=>$csrf];
    }

    private function current():array
    {
        $cookie=$_COOKIE[self::COOKIE]??'';
        if(!is_string($cookie)||!preg_match('/^([1-9][0-9]{0,9})\.([a-f0-9]{64})(?:\.([a-f0-9]{32}))?$/D',$cookie,$parts))Http::fail(401,self::DENIED);
        $id=(int)$parts[1];
        $user=$this->db->one('SELECT * FROM users WHERE id=?',[$id]);
        $hash=$this->accountHash($user);
        if(!$hash)Http::fail(401,self::DENIED);
        $company=(int)$user['company_id'];
        $hash=WebsitePanelMember::storeKey($this->db,$company,$hash);
        if(isset($parts[3])){
            $member=WebsitePanelMember::byId($this->db,$parts[3]);
            if(!$member)Http::fail(401,self::DENIED);
            $hash=WebsitePanelMember::sessionKey($user,$hash,$member);
            $user['websiteMemberId']=$member['member_id'];
            $user['websiteMemberName']=$member['username'];
            $user['websiteLevel']=$member['access_level'];
        }
        $token=hash_hmac('sha256',"panel:$company:$id:".$parts[2],$hash);
        $session=$this->db->one('SELECT csrf,token,expires FROM website_sessions WHERE token=? AND user_id=? AND expires>?',[$token,$id,time()]);
        if(!$session)Http::fail(401,self::DENIED);
        $actor=[...$user,...$session,'websiteSessionCompany'=>$company,'websitePanel'=>true];
        (new AdminMfaStore($this->db,$this->config))->assertSession($actor);
        return $actor;
    }

    public function handle(string $path,string $method):never
    {
        PortalAccess::assertRole($this->config,'client');
        if(!WebsitePortalAvailability::managementOpen()||!WebsiteSchema::sessionsReady($this->db))Http::fail(503,'Site yönetimi geçici olarak kapalı.');
        $operation=substr($path,strlen(self::PREFIX));
        if($operation==='login'&&$method==='POST')Http::json($this->authenticate(Http::body(4096)));
        $user=$this->current();
        $company=$user['websiteSessionCompany'];
        if(isset($_GET['company'])&&$_GET['company']!==(string)$company)Http::fail(403,'Mağaza eşleşmedi.');
        if($method!=='GET')$this->security->csrf($user);
        if($operation==='me'&&$method==='GET')Http::json(['company'=>$company,'csrf'=>$user['csrf'],'store'=>$this->entry($company),
            'loginUrl'=>WebsiteDomainLogin::loginUrl($this->db,$company),'member'=>$user['websiteMemberName']??null]);
        if($operation==='logout'&&$method==='POST'){
            $this->db->run('DELETE FROM website_sessions WHERE token=? AND user_id=?',[$user['token'],$user['id']]);
            $this->cookie('',time()-3600);
            Http::json(['signedOut'=>true]);
        }
        if($operation==='manage'||str_starts_with($operation,'manage/')){
            $level=$user['websiteLevel']??'manager';
            WebsitePanelMember::enforce($level,$operation,$method,$_GET['desk']??null);
            if($operation==='manage'&&$method==='GET'&&in_array($_GET['desk']??'',['account','grants'],true)){
                $key=$_GET['site']??null;
                if(!is_string($key))Http::fail(404,'Site bulunamadı.');
                $project=(new WebsiteProjects($this->db))->row($company,$key);
                $site=json_decode($project['payload'],true,32,JSON_THROW_ON_ERROR);
                $username=$user['websiteMemberName']??LoginIdentity::read($this->db,(int)$user['id'])??'Ana hesap';
                $rows=[['Kullanıcı adı',$username],['Web sitesi',$site['brand']],['Yetki',WebsiteOwnerAccess::LEVELS[$level]??'Tanımsız']];
                if($_GET['desk']==='account'){
                    if(!isset($user['websiteMemberId']))$rows=[...$rows,...$this->companyDetails($company)];
                    $rows[]=['Oturum bitişi',gmdate('Y-m-d H:i',$user['expires']).' UTC'];
                }else $rows[]=['Kullanıcı yönetimi','Omnigo Yöneticisi'];
                header('Cache-Control: private, no-store');
                Http::json(['head'=>['Hesap bilgisi','Değer'],'rows'=>$rows,'note'=>'Bu erişim yalnız seçili mağaza için geçerlidir.']);
            }
            $_GET['company']=(string)$company;
            (new WebsiteRoutes($this->db,$this->security))->handle('/api/websites'.substr($operation,6),$method,$user);
        }
        Http::fail(404,'Web işlemi bulunamadı.');
    }

    /** Read only the company fields intended for the store's primary web account. */
    private function companyDetails(int $company):array
    {
        $record=$this->db->one('SELECT c.name,p.payload FROM companies c LEFT JOIN company_profiles p ON p.company_id=c.id WHERE c.id=?',[$company]);
        if(!$record)return [];
        $profile=json_decode($record['payload']??'{}',true,32,JSON_THROW_ON_ERROR);
        $details=[['Mağaza',$record['name']]];
        foreach(['phone'=>'Telefon','email'=>'İletişim e-postası','address'=>'Adres'] as $key=>$label){
            $value=$profile[$key]??null;
            if(is_string($value)&&trim($value)!=='')$details[]=[$label,trim($value)];
        }
        return $details;
    }
}

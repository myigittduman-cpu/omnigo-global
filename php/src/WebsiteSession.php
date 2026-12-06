<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteSession
{
    private const COOKIE='omnigo_website_session';

    public function __construct(private Database $db,private Security $security,private array $config,private string $role='admin'){}

    public static function required(int $company):bool
    {
        $companies=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_SEPARATE_LOGIN_COMPANIES','separateLoginCompanies');
        return $company>0&&in_array((string)$company,array_map('trim',explode(',',$companies)),true);
    }

    private function credentialPath(int $company):string
    {
        return dirname(__DIR__).'/storage/website-credential-'.($this->role==='client'?'client-':'').$company.'.json';
    }

    public static function customerAccount(int $company):int
    {
        $accounts=json_decode(WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_CUSTOMER_ACCOUNTS','customerSiteAccounts'),true,8);
        return is_int($accounts[$company]??null)?max(0,$accounts[$company]):0;
    }

    public static function isCustomer(int $company,array $user):bool
    {
        return ($user['role']??null)==='client'&&(int)($user['company_id']??0)===$company
            &&(int)($user['id']??0)>0&&(int)$user['id']===self::customerAccount($company);
    }

    public static function siteOnly(int $company):bool
    {
        $companies=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_SITE_ONLY_CUSTOMERS','siteOnlyCustomers');
        return $company>0&&in_array((string)$company,array_map('trim',explode(',',$companies)),true);
    }

    public static function isSiteOnlyAccount(array $user):bool
    {
        $company=(int)($user['company_id']??0);
        return self::siteOnly($company)&&self::isCustomer($company,$user);
    }

    private function allowed(int $company,array $user):bool
    {
        return $this->role==='admin'?WebsitePortalAvailability::operatorAllowed($user):self::isCustomer($company,$user);
    }

    private function cookieName(int $company):string
    {
        return self::COOKIE.($this->role==='client'?'_client_':'_').$company;
    }

    public function configured(int $company):bool
    {
        return is_file($this->credentialPath($company));
    }

    private function credential(int $company):array
    {
        $path=$this->credentialPath($company);
        $value=is_file($path)?json_decode((string)file_get_contents($path),true,8):null;
        if(!is_array($value)||!is_string($value['hash']??null)||!is_int($value['userId']??null))Http::fail(404,'Siteye özel giriş henüz kurulmadı.');
        return $value;
    }

    public function provision(int $company,array $user,array $input):array
    {
        if(!WebsitePortalAvailability::companyAllowed($company)||!self::required($company)||!$this->allowed($company,$user))Http::fail(403,'Site girişini yalnız bu mağaza için atanmış hesap kurabilir.');
        $path=$this->credentialPath($company);
        $write=function()use($company,$user,$input,$path){
            $current=$this->db->one('SELECT * FROM users WHERE id=?'.$this->db->lock(),[$user['id']]);
            if(!$current||!$this->allowed($company,$current))Http::fail(403,'Site hesabı doğrulanamadı.');
            if(is_file($path))Http::fail(409,'Site şifresi daha önce oluşturuldu.');
            $account=Validation::account(['email'=>$current['email'],'name'=>$current['name'],'password'=>$input['password']??null]);
            if(Security::verifyPassword($account['password'],$current['password']))Http::fail(400,'Site şifresi uygulama şifresinden farklı olmalıdır.');
            $temporary=tempnam(dirname($path),'.website-credential-');
            if($temporary===false)Http::fail(503,'Site şifresi kaydedilemedi.');
            try{
                $contents=json_encode(['userId'=>(int)$current['id'],'hash'=>Security::hashPassword($account['password'])],JSON_THROW_ON_ERROR);
                if(!chmod($temporary,0600)||file_put_contents($temporary,$contents,LOCK_EX)!==strlen($contents)||!rename($temporary,$path))Http::fail(503,'Site şifresi kaydedilemedi.');
            }finally{if(is_file($temporary))unlink($temporary);}
            return ['created'=>true];
        };
        return $this->db->pdo->inTransaction()?$write():$this->db->transaction($write);
    }

    private function sessionHash(int $company,string $token,string $passwordHash):string
    {
        return hash_hmac('sha256','website:'.$company.':'.$token,$passwordHash);
    }

    private function cookie(int $company,string $token,int $expires):void
    {
        setcookie($this->cookieName($company),$token,['expires'=>$expires,'path'=>'/api/','secure'=>str_starts_with($this->config['origin'],'https://'),'httponly'=>true,'samesite'=>'Strict']);
    }

    public function login(int $company,array $input):array
    {
        $this->security->consumeAttempt(hash('sha256','website-login:'.$this->role.':'.$company.':'.($_SERVER['REMOTE_ADDR']??'local')));
        $identifier=Validation::text($input['identifier']??null,'E-posta veya kullanıcı adı',200);
        $password=$input['password']??null;
        if(!is_string($password)||strlen($password)>128)Http::fail(400,'Giriş bilgilerini kontrol edin.');
        $credential=$this->credential($company);
        $user=$this->db->one('SELECT * FROM users WHERE id=?',[$credential['userId']]);
        $username=$user&&$this->role==='client'?LoginIdentity::read($this->db,(int)$user['id']):null;
        $matched=$user&&(strcasecmp($identifier,$user['email'])===0||($username!==null&&strcasecmp($identifier,$username)===0));
        if(!Security::verifyPassword($password,$credential['hash'])||!$matched||!$this->allowed($company,$user)||!$this->security->active((int)$user['id']))Http::fail(401,'E-posta, kullanıcı adı veya site şifresi hatalı.');
        if((new AdminMfaStore($this->db,$this->config))->enabled($user)){
            return (new AdminEmailMfa($this->db,$this->config))->start($user,'website',false,$company);
        }
        return $this->start($company,$user,false);
    }

    public function start(int $company,array $user,bool $mfa):array
    {
        $credential=$this->credential($company);
        if((int)$user['id']!==$credential['userId']||!$this->allowed($company,$user)||!$this->security->active((int)$user['id']))Http::fail(401,'Site hesabı doğrulanamadı.');
        $token=bin2hex(random_bytes(32));$csrf=bin2hex(random_bytes(32));$expires=time()+14400;
        $hash=$this->sessionHash($company,$token,$credential['hash']);
        $this->db->run('DELETE FROM website_sessions WHERE expires<=?',[time()]);
        $this->db->run('INSERT INTO website_sessions(token,user_id,csrf,expires) VALUES(?,?,?,?)',[$hash,$user['id'],$csrf,$expires]);
        if($mfa)(new AdminMfaStore($this->db,$this->config))->markSession($hash,(int)$user['id'],$expires);
        $this->cookie($company,$token,$expires);
        return ['user'=>Security::publicUser($user),'csrf'=>$csrf];
    }

    public function user(int $company):array
    {
        $token=$_COOKIE[$this->cookieName($company)]??'';
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))Http::fail(401,'Site hesabınızla giriş yapın.');
        $credential=$this->credential($company);
        $hash=$this->sessionHash($company,$token,$credential['hash']);
        $user=$this->db->one('SELECT u.*,s.csrf,s.token FROM users u JOIN website_sessions s ON s.user_id=u.id WHERE s.token=? AND s.expires>? AND u.id=?',[$hash,time(),$credential['userId']]);
        if(!$user||!$this->allowed($company,$user)||!$this->security->active((int)$user['id']))Http::fail(401,'Site oturumunuz sona erdi.');
        (new AdminMfaStore($this->db,$this->config))->assertSession($user);
        return [...$user,'websiteSessionCompany'=>$company];
    }

    public function logout(int $company,array $user):void
    {
        $this->db->run('DELETE FROM website_sessions WHERE token=?',[$user['token']]);
        $this->cookie($company,'',time()-3600);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteSession
{
    private const COOKIE='omnigo_website_session';

    public function __construct(private Database $db,private Security $security,private array $config){}

    public static function required(int $company):bool
    {
        $companies=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_SEPARATE_LOGIN_COMPANIES','separateLoginCompanies');
        return $company>0&&in_array((string)$company,array_map('trim',explode(',',$companies)),true);
    }

    private function credentialPath(int $company):string
    {
        return dirname(__DIR__).'/storage/website-credential-'.$company.'.json';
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
        if(!WebsitePortalAvailability::companyAllowed($company)||!self::required($company)||!WebsitePortalAvailability::operatorAllowed($user))Http::fail(403,'Site girişini yalnız atanmış Omnigo yöneticisi kurabilir.');
        $path=$this->credentialPath($company);
        $write=function()use($user,$input,$path){
            $current=$this->db->one('SELECT * FROM users WHERE id=?'.$this->db->lock(),[$user['id']]);
            if(!$current||!WebsitePortalAvailability::operatorAllowed($current))Http::fail(403,'Yönetici hesabı doğrulanamadı.');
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
        setcookie(self::COOKIE.'_'.$company,$token,['expires'=>$expires,'path'=>'/api/','secure'=>str_starts_with($this->config['origin'],'https://'),'httponly'=>true,'samesite'=>'Strict']);
    }

    public function login(int $company,array $input):array
    {
        $this->security->consumeAttempt(hash('sha256','website-login:'.$company.':'.($_SERVER['REMOTE_ADDR']??'local')));
        $identifier=Validation::text($input['identifier']??null,'E-posta',200);
        $password=$input['password']??null;
        if(!is_string($password)||strlen($password)>128)Http::fail(400,'Giriş bilgilerini kontrol edin.');
        $credential=$this->credential($company);
        $user=$this->db->one('SELECT * FROM users WHERE id=?',[$credential['userId']]);
        if(!Security::verifyPassword($password,$credential['hash'])||!$user||strcasecmp($identifier,$user['email'])!==0||!WebsitePortalAvailability::operatorAllowed($user)||!$this->security->active((int)$user['id']))Http::fail(401,'E-posta veya site şifresi hatalı.');
        if((new AdminMfaStore($this->db,$this->config))->enabled($user)){
            return (new AdminEmailMfa($this->db,$this->config))->start($user,'website',false,$company);
        }
        return $this->start($company,$user,false);
    }

    public function start(int $company,array $user,bool $mfa):array
    {
        $credential=$this->credential($company);
        if((int)$user['id']!==$credential['userId']||!WebsitePortalAvailability::operatorAllowed($user)||!$this->security->active((int)$user['id']))Http::fail(401,'Site hesabı doğrulanamadı.');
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
        $token=$_COOKIE[self::COOKIE.'_'.$company]??'';
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))Http::fail(401,'Site hesabınızla giriş yapın.');
        $credential=$this->credential($company);
        $hash=$this->sessionHash($company,$token,$credential['hash']);
        $user=$this->db->one('SELECT u.*,s.csrf,s.token FROM users u JOIN website_sessions s ON s.user_id=u.id WHERE s.token=? AND s.expires>? AND u.id=?',[$hash,time(),$credential['userId']]);
        if(!$user||!WebsitePortalAvailability::operatorAllowed($user)||!$this->security->active((int)$user['id']))Http::fail(401,'Site oturumunuz sona erdi.');
        (new AdminMfaStore($this->db,$this->config))->assertSession($user);
        return [...$user,'websiteSessionCompany'=>$company];
    }

    public function logout(int $company,array $user):void
    {
        $this->db->run('DELETE FROM website_sessions WHERE token=?',[$user['token']]);
        $this->cookie($company,'',time()-3600);
    }
}

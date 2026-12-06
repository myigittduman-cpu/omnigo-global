<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteSessionRoutes
{
    public function __construct(private Database $db,private Security $security,private array $config){}

    public function handle(string $path,string $method):void
    {
        if(!str_starts_with($path,'/api/website-session/'))return;
        $company=filter_var($_GET['company']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
        if($company===false)Http::fail(400,'Mağaza seçin.');
        $operation=substr($path,strlen('/api/website-session/'));
        $required=WebsiteSession::required($company);
        $session=new WebsiteSession($this->db,$this->security,$this->config);
        if($operation==='status'&&$method==='GET')Http::json(['required'=>$required,'configured'=>$required&&$session->configured($company)]);
        if(!$required||!WebsitePortalAvailability::companyAllowed($company))Http::fail(404,'Siteye özel giriş bu mağazada açık değil.');
        if(!WebsiteSchema::sessionsReady($this->db))Http::fail(503,'Site oturumları henüz hazır değil.');
        if($operation==='setup'&&$method==='POST'){
            $user=$this->security->user();
            $this->security->csrf($user);
            Http::json($session->provision($company,$user,Http::body(2048)),201);
        }
        if($operation==='login'&&$method==='POST')Http::json($session->login($company,Http::body(4096)));
        if($operation==='mfa/verify'&&$method==='POST'){
            $mfa=new AdminEmailMfa($this->db,$this->config);
            Http::json($mfa->verify(Http::body(2048),null,fn(array $user)=>$session->start($company,$user,true),$company));
        }
        if($operation==='mfa/resend'&&$method==='POST')Http::json((new AdminEmailMfa($this->db,$this->config))->resend(Http::body(2048),null,$company));
        $user=$session->user($company);
        if($method!=='GET')$this->security->csrf($user);
        if($operation==='me'&&$method==='GET')Http::json(['user'=>Security::publicUser($user),'csrf'=>$user['csrf']]);
        if($operation==='logout'&&$method==='POST'){
            $session->logout($company,$user);
            Http::json(['signedOut'=>true]);
        }
        if($operation==='manage'||str_starts_with($operation,'manage/')){
            (new WebsiteRoutes($this->db,$this->security))->handle('/api/websites'.substr($operation,6),$method,$user);
        }
        Http::fail(404,'Site işlemi bulunamadı.');
    }
}

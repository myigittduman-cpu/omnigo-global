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
        $role=$_GET['audience']??($this->config['portal_role']??'admin');
        if(!in_array($role,['admin','client'],true))Http::fail(400,'Site giriş alanı geçersiz.');
        PortalAccess::assertRole($this->config,$role);
        $required=WebsiteSession::required($company);
        $session=new WebsiteSession($this->db,$this->security,$this->config,$role);
        if($role==='client'&&$required&&WebsiteSession::customerAccount($company)===0)Http::fail(404,'Bu mağazanın müşteri sitesi yönetimi henüz açılmadı.');
        $siteOnlyCustomer=$role==='client'&&$required&&WebsiteSession::siteOnly($company);
        if($operation==='status'&&$method==='GET')Http::json(['required'=>$required,'configured'=>$required&&$session->configured($company),'customer'=>$role==='client'&&$required,'siteOnlyCustomer'=>$siteOnlyCustomer]);
        if(!$required||!WebsitePortalAvailability::companyAllowed($company))Http::fail(404,'Siteye özel giriş bu mağazada açık değil.');
        if(!WebsiteSchema::sessionsReady($this->db))Http::fail(503,'Site oturumları henüz hazır değil.');
        if($operation==='setup'&&$method==='POST'){
            $user=$this->security->user();
            $this->security->csrf($user);
            Http::json($session->provision($company,$user,Http::body(2048)),201);
        }
        if(in_array($operation,['setup/request','setup/verify'],true)&&$method==='POST'){
            if($role!=='admin'&&!$siteOnlyCustomer)Http::fail(403,'Bu doğrulama bu giriş alanında kullanılamaz.');
            if($session->configured($company))Http::fail(409,'Site şifresi daha önce oluşturuldu.');
            $mfa=new AdminEmailMfa($this->db,$this->config);
            if($operation==='setup/request'){
                $id=$siteOnlyCustomer?WebsiteSession::customerAccount($company):filter_var(WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_OPERATOR_ID','operator'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $operator=$id!==false?$this->db->one('SELECT * FROM users WHERE id=?',[$id]):null;
                if(!$operator||!($siteOnlyCustomer?WebsiteSession::isCustomer($company,$operator):WebsitePortalAvailability::operatorAllowed($operator)))Http::fail(503,'Site hesabı tanımlanmamış.');
                Http::json($mfa->start($operator,'site-setup',false,$company));
            }
            $input=Http::body(2048);
            Http::json($mfa->verify($input,null,fn(array $user)=>$session->provision($company,$user,$input),$company,true),201);
        }
        if($operation==='login'&&$method==='POST')Http::json($session->login($company,Http::body(4096)));
        if($operation==='mfa/verify'&&$method==='POST'){
            if($role!=='admin')Http::fail(403,'Bu doğrulama Omnigo yönetici hesabına özeldir.');
            $mfa=new AdminEmailMfa($this->db,$this->config);
            Http::json($mfa->verify(Http::body(2048),null,fn(array $user)=>$session->start($company,$user,true),$company));
        }
        if($operation==='mfa/resend'&&$method==='POST'&&$role==='admin')Http::json((new AdminEmailMfa($this->db,$this->config))->resend(Http::body(2048),null,$company));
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

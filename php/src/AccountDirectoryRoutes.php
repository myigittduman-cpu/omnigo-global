<?php
declare(strict_types=1);
namespace Omnigo;

final class AccountDirectoryRoutes
{
    public function __construct(private Database $db){}
    public function handle(string $path,string $method,array $actor):void
    {
        if(preg_match('#^/api/account/portraits/(\d+)$#D',$path,$match)&&$method==='GET')(new AccountPortrait($this->db))->show($actor,(int)$match[1]);
        if(!str_starts_with($path,'/api/admin/users'))return;
        Security::admin($actor);$directory=new AccountDirectory($this->db);$writer=new AccountDirectoryWriter($this->db);
        if($path==='/api/admin/users'){
            if(isset($_GET['webPurchase'])){
                if($method!=='POST')Http::fail(405,'Desteklenmeyen işlem.');
                if(!class_exists(WebsiteDomainPurchase::class))Http::fail(404,'Tescil hizmeti kurulu değil.');
                WebsiteOwnerAccess::requireOwner($this->db,$actor);
                header('Cache-Control: private, no-store');
                $registrar=new WebsiteDomainPurchase($this->db,dirname(__DIR__).'/storage');
                Http::json($registrar->action($actor,Http::body(65536,true)));
            }
            if($method==='GET'&&isset($_GET['webSetup'])){
                $enabled=class_exists(WebsiteManagedDns::class)&&WebsiteOwnerAccess::allowed($this->db,$actor);
                if(!$enabled)Http::json(['owner'=>false]);
                $storage=dirname(__DIR__).'/storage';
                $registry=WebsitePanelMember::registry($this->db)??Http::fail(503,'Web bağlantısı açılamadı.');
                $status=(new WebsitePages($this->db,$registry,$storage))->status(0);
                Http::json(['owner'=>true,'ready'=>$status['dnsConnected'],'connection'=>$status['revision'],
                    'registration'=>class_exists(WebsiteDomainPurchase::class)&&$status['spaceshipChecked']]);
            }
            if(isset($_GET['webAccess'])){
                if(!class_exists(WebsiteOwnerAccess::class))Http::fail(404,'Web paneli kurulu değil.');
                WebsiteOwnerAccess::requireAccountManager($this->db,$actor);
                header('Cache-Control: private, no-store');
                $company=filter_var($_GET['company']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!$company||$_GET['webAccess']!=='1')Http::fail(400,'Mağaza seçin.');
                if(!PortalCompanies::find($this->db,$company))Http::fail(404,'Mağaza bulunamadı.');
                if(isset($_GET['operation'])){
                    WebsiteOwnerAccess::requireOwner($this->db,$actor);
                    if(!class_exists(WebsiteOwnerOperations::class))Http::fail(503,'Bakım araçları hazırlanıyor.');
                    (new WebsiteOwnerOperations($this->db,dirname(__DIR__).'/storage'))->handle($actor,$company,$method,$_GET['operation']);
                }
                $access=new WebsiteOwnerAccess($this->db);
                if($method==='GET')Http::json($access->overview($actor,$company));
                if($method==='POST'){
                    $input=Http::body(4096);
                    if(($input['company']??null)!==$company)Http::fail(409,'Mağaza değişti.');
                    $access->change($actor,$company,$input);
                    Http::json(['saved'=>true]);
                }
                Http::fail(405,'Web işlemi desteklenmiyor.');
            }
            if($method==='GET'){
                $result=$directory->listing($actor,$_GET);
                if(class_exists(WebsiteOwnerAccess::class))$result['webAccess']=WebsiteOwnerAccess::canManageAccounts($this->db,$actor);
                Http::json($result);
            }
            if($method==='POST'){
                $body=Http::body();
                if(($body['role']??null)==='client')$body['storeRole']=CustomerAccountRoles::requestedRole($body['storeRole']??null);
                Http::json(['user'=>$writer->save($actor,null,$body)],201);
            }
        }
        if(preg_match('#^/api/admin/users/(\d+)(?:/(portrait|sessions))?$#D',$path,$match)){
            $id=(int)$match[1];$action=$match[2]??'';
            if($method!=='GET'&&class_exists(WebsiteOwnerAccess::class))WebsiteOwnerAccess::protectAccount($this->db,$actor,$id);
            if($action===''&&$method==='GET')Http::json(['user'=>AccountDirectory::publicRow($directory->row($id))]);
            if($action===''&&$method==='PUT')Http::json(['user'=>$writer->save($actor,$id,Http::body())]);
            if($action===''&&$method==='DELETE'){$writer->remove($actor,$id,Http::body());Http::json(['removed'=>true]);}
            if($action==='portrait'&&in_array($method,['POST','DELETE'],true)){
                $bytes=null;$data=$method==='DELETE'?Http::body():$_POST;
                if($method==='POST'){$file=$_FILES['portrait']??[];if(($file['error']??1)!==UPLOAD_ERR_OK||($file['size']??0)>2097152||!is_uploaded_file($file['tmp_name']??''))Http::fail(400,'En fazla 2 MB boyutunda bir profil resmi seçin.');$bytes=file_get_contents($file['tmp_name']);}
                Http::json(['user'=>(new AccountPortrait($this->db))->save($actor,$id,$data['revision']??null,$bytes)]);
            }
            if($action==='sessions'&&$method==='POST'){
                $data=Http::body();TransactionRetry::run($this->db,function()use($directory,$actor,$id,$data){$this->db->one('SELECT id FROM users WHERE id=?'.$this->db->lock(),[$id]);$directory->assertRevision($directory->row($id),$data['revision']??null);$directory->revoke($id);$directory->audit($actor,$id,'Açık oturumlar kapatıldı');});Http::json(['revoked'=>true]);
            }
        }
        Http::fail(405,'İşlem desteklenmiyor.');
    }
}

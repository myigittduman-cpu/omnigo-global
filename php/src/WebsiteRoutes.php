<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function publicHandle(string $path,string $method):void
    {
        if($path==='/api/website-public/orders'){
            if($method!=='POST')Http::fail(405,'Bu site işlemi desteklenmiyor.');
            if(!WebsiteSchema::ordersReady($this->db))Http::fail(503,'Site siparişleri henüz hazır değil.');
            $key=$_GET['site']??'';
            if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Yayımlanmış site bulunamadı.');
            if(!$this->db->one('SELECT project_key FROM website_projects WHERE project_key=?',[$key]))Http::fail(404,'Yayımlanmış site bulunamadı.');
            try{$this->security->consumeAttempt(hash('sha256','website-order:'.$key.':'.($_SERVER['REMOTE_ADDR']??'unknown')));}
            catch(HttpError $error){if($error->getCode()!==429)throw $error;header('Retry-After: 900');Http::fail(429,'Çok fazla sipariş denemesi yapıldı. 15 dakika sonra tekrar deneyin.');}
            Http::json(WebsiteOrders::local($this->db)->place($key,Http::body(18000)),201);
        }
        if(!in_array($path,['/api/website-public','/api/website-public/media'],true))return;
        if($method!=='GET')Http::fail(405,'Bu site işlemi desteklenmiyor.');if(!WebsiteSchema::ready($this->db))Http::fail(404,'Site bulunamadı.');
        $key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');$data=(new WebsiteProjects($this->db))->publicData($key);
        if($path==='/api/website-public/media')(new WebsiteMedia($this->db))->show($key,(string)($_GET['key']??''),$data['site']);Http::json($data);
    }
    public function handle(string $path,string $method,array $user):void
    {
        if(!in_array($path,['/api/websites','/api/websites/media','/api/websites/publish','/api/websites/unpublish','/api/websites/domain','/api/websites/domain-verify','/api/websites/export','/api/websites/orders'],true))return;
        $company=$this->security->company($user,$_GET['company']??null);
        WebsitePortalAvailability::requireManagement($company,$user);
        if(WebsiteSession::required($company)&&($user['websiteSessionCompany']??null)!==$company){
            $workspaceRead=$method==='GET'&&(($path==='/api/websites'&&!isset($_GET['site']))||($path==='/api/websites/orders'&&!isset($_GET['order'])));
            if(!$workspaceRead)Http::fail(401,'Siteye özel hesabınızla giriş yapın.');
        }
        if(($user['websiteSessionCompany']??null)===$company&&$user['role']==='client'){
            $projectRead=$path==='/api/websites'&&in_array($method,['GET','PUT'],true);
            if(!$projectRead&&!in_array($path,['/api/websites/media','/api/websites/orders'],true)){
                Http::fail(403,'Bu işlem Omnigo yönetimine ayrılmıştır.');
            }
        }
        WebsiteAccess::require($this->db,$user,$company);$projects=new WebsiteProjects($this->db);$key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');
        if($path==='/api/websites'&&$key===''){
            if($method==='GET'){
                $items=$projects->listing($company);
                foreach($items as &$item)$item['sharedStock']=WebsiteOrderStock::enabled($item['key']);
                unset($item);
                Http::json(['items'=>$items]);
            }
            if($method==='POST')Http::json($projects->create($company,$user),201);
        }
        $projects->row($company,$key);
        if($path==='/api/websites/orders'){
            if(!WebsiteSchema::ordersReady($this->db))Http::fail(503,'Site siparişleri henüz hazır değil.');
            $orders=WebsiteOrders::local($this->db);
            $order=$_GET['order']??'';
            if(!is_string($order))Http::fail(404,'Site siparişi bulunamadı.');
            if($method==='GET'){
                if($order!=='')Http::json($orders->detail($company,$key,$order));
                if(($_GET['summary']??null)==='1')Http::json($orders->report($key));
                $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
                if($page===false)Http::fail(400,'Sayfa numarasını kontrol edin.');
                Http::json($orders->listing($key,$page,($_GET['view']??null)==='returns',TablePageSize::resolve($_GET['pageSize']??null,25)));
            }
            if($method==='PATCH')Http::json($orders->update($company,$key,$order,Http::body(2048)['status']??null,$user));
            Http::fail(405,'Bu site işlemi desteklenmiyor.');
        }
        if($path==='/api/websites/export'&&$method==='GET')(new WebsiteExport($this->db))->download($key);
        if($path==='/api/websites'){
            if($method==='GET'){
                $result=$projects->read($company,$key);
                if(FiestaWebOrders::matches($company,$key)){
                    $result+=FiestaParasutInventory::local()->management($company,$key,$user);
                }
                Http::json($result);
            }
            if($method==='PUT')Http::json($projects->save($company,$key,Http::body(4194304),$user));
        }
        if($path==='/api/websites/media'){
            if($method==='POST')Http::json((new WebsiteMedia($this->db))->upload($key,Http::body(7000000)),201);
            if($method==='GET')(new WebsiteMedia($this->db))->show($key,(string)($_GET['key']??''));
        }
        if(in_array($path,['/api/websites/publish','/api/websites/unpublish'],true)&&$method==='POST')Http::json($projects->publish($company,$key,Http::body(),$user,$path==='/api/websites/publish'));
        $domains=new WebsiteDomains($this->db);if($path==='/api/websites/domain'){if($method==='GET')Http::json($domains->read($company,$key));if($method==='PUT')Http::json($domains->save($company,$key,Http::body()));}
        if($path==='/api/websites/domain-verify'&&$method==='POST')Http::json($domains->verify($company,$key));
        Http::fail(405,'Bu site işlemi desteklenmiyor.');
    }
}

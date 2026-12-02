<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function publicHandle(string $path,string $method):void
    {
        if(!in_array($path,['/api/website-public','/api/website-public/media'],true))return;
        if($method!=='GET')Http::fail(405,'Bu site işlemi desteklenmiyor.');if(!WebsiteSchema::ready($this->db))Http::fail(404,'Site bulunamadı.');
        $key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');$data=(new WebsiteProjects($this->db))->publicData($key);
        if($path==='/api/website-public/media')(new WebsiteMedia($this->db))->show($key,(string)($_GET['key']??''),$data['site']);Http::json($data);
    }
    public function handle(string $path,string $method,array $user):void
    {
        if(!in_array($path,['/api/websites','/api/websites/media','/api/websites/publish','/api/websites/unpublish','/api/websites/domain','/api/websites/domain-verify','/api/websites/export'],true))return;
        $company=$this->security->company($user,$_GET['company']??null);WebsiteAccess::require($this->db,$user,$company);$projects=new WebsiteProjects($this->db);$key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');
        if($path==='/api/websites'&&$key===''){
            if($method==='GET')Http::json(['items'=>$projects->listing($company)]);if($method==='POST')Http::json($projects->create($company,$user),201);
        }
        $projects->row($company,$key);
        if($path==='/api/websites/export'&&$method==='GET')(new WebsiteExport($this->db))->download($key);
        if($path==='/api/websites'){
            if($method==='GET')Http::json($projects->read($company,$key));if($method==='PUT')Http::json($projects->save($company,$key,Http::body(4194304),$user));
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

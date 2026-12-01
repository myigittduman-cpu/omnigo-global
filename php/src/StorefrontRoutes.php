<?php
declare(strict_types=1);
namespace Omnigo;

final class StorefrontRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function handle(string $path,string $method,array $user):void
    {
        if(!in_array($path,['/api/storefront','/api/storefront/products','/api/storefront/test-orders'],true))return;
        Security::admin($user);$company=$this->security->company($user,$_GET['company']??null);
        StorefrontPilot::require($this->db,$user,$company);$site=new StorefrontSite($this->db);
        if($path==='/api/storefront'&&$method==='GET')Http::json($site->read($user,$company));
        if($path==='/api/storefront'&&$method==='PUT')Http::json($site->save($user,$company,Http::body(131072)));
        if($path==='/api/storefront/test-orders'&&$method==='POST')Http::json($site->order($user,$company,Http::body(32768)),201);
        if($path==='/api/storefront/products'&&$method==='GET'){
            $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT);$query=$_GET['query']??'';
            if($page===false||!is_string($query))Http::fail(400,'Ürün aramasını kontrol edin.');
            Http::json((new StorefrontCatalog($this->db))->listing($company,$query,$page));
        }
        Http::fail(405,'Bu pilot işlemi desteklenmiyor.');
    }
}

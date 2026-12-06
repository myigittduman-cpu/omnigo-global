<?php
declare(strict_types=1);
namespace Omnigo;

final class StorefrontRoutes
{
    public function __construct(private Database $db,private Security $security){}
    public function handle(string $path,string $method,array $user):void
    {
        if(!in_array($path,['/api/storefront','/api/storefront/products','/api/storefront/test-orders','/api/storefront/media','/api/storefront/frame'],true))return;
        Security::admin($user);$company=$this->security->company($user,$_GET['company']??null);
        WebsitePortalAvailability::requireManagement($company,$user);
        if(WebsiteSession::required($company))Http::fail(404,'Bu mağaza ayrı web sitesi yönetimini kullanıyor.');
        StorefrontPilot::require($this->db,$user,$company);$site=new StorefrontSite($this->db);
        if($path==='/api/storefront/frame'&&$method==='GET'){
            header('Content-Type: text/html; charset=utf-8');
            header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https://koctas.mirakl.net https://img.pzrmcdn.com; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
            echo '<!doctype html><html lang="tr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Site önizlemesi</title><link rel="stylesheet" href="/storefront.css"><link rel="stylesheet" href="/storefront-frame.css"><link rel="stylesheet" href="/storefront-shop.css"></head><body><div class="storefront-preview" data-site-frame-root></div><script type="module" src="/storefront-frame.js"></script></body></html>';exit;
        }
        if($path==='/api/storefront/media'){
            if(!IntegrationImportSchema::tableAvailable($this->db,'storefront_media','asset_key'))Http::fail(503,'Site görsel alanı hazırlanıyor.');
            $media=new StorefrontMedia($this->db);
            if($method==='POST')Http::json($media->upload($user,$company,Http::body(7000000)),201);
            if($method==='GET')$media->show($user,$company,$_GET['key']??null);
        }
        if($path==='/api/storefront'&&$method==='GET')Http::json($site->read($user,$company));
        if($path==='/api/storefront'&&$method==='PUT')Http::json($site->save($user,$company,Http::body(4194304)));
        if($path==='/api/storefront/test-orders'&&$method==='POST')Http::json($site->order($user,$company,Http::body(32768)),201);
        if($path==='/api/storefront/products'&&$method==='GET'){
            $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT);$query=$_GET['query']??'';
            if($page===false||!is_string($query))Http::fail(400,'Ürün aramasını kontrol edin.');
            Http::json((new StorefrontCatalog($this->db))->listing($company,$query,$page));
        }
        Http::fail(405,'Bu pilot işlemi desteklenmiyor.');
    }
}

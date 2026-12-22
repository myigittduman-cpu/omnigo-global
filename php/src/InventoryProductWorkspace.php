<?php
declare(strict_types=1);
namespace Omnigo;

/** Ürün kartı mevcut mağaza, alan ve işlem yetkileriyle okunur. */
final class InventoryProductWorkspace
{
    public function __construct(private Database $db){}
    public function read(int $company,string $key,array $user):array
    {
        if(($user['role']??'')!=='admin'&&!CustomerPermissions::storeOperator($this->db,$user,$company))Http::fail(403,'Bu mağazada ürün yönetimi yetkiniz yok.');
        $policy=new CustomerPermissions($this->db,$company);
        if(($user['role']??'')!=='admin'&&(int)($user['company_id']??0)!==$company)Http::fail(403,'Bu mağazaya erişemezsiniz.');
        $policy->require($user,'inventory');
        $flags=CustomerSensitiveVisibility::flags($this->db,$user,$company,'inventory');
        $caps=InventoryPermissionPolicy::capabilities($policy,$user);
        $data=CustomerSensitiveVisibility::redact(InventoryPermissionPolicy::listing(
            (new InventoryRead($this->db))->productDetail($company,$key,$flags,true),$caps),$flags);
        $item=$data['items'][0];
        if(!empty($item['manual']))$item['manualDetails']=InventoryProductContent::details($this->db,$company,$item['key']);
        $item['localPrices']=(new InventoryLocalPrices($this->db))->read($company,$item['key']);
        if(empty($caps['viewSales']))foreach($item['marketplaceStocks']??[] as $i=>$stock)unset($item['marketplaceStocks'][$i]['offerPriceCents']);
        if(!empty($caps['viewMarketplaceStocks'])&&empty($item['removed'])){
            $product=['product_key'=>$item['key'],'barcode'=>$item['barcode']];
            $item['relatedMarketplaceStocks']=(new InventoryOrderCatalogueMatch($this->db))->relatedStocks($company,$product);
        }
        $item['sensitiveVisibility']=$flags;
        return ['item'=>$item,'settings'=>$data['settings'],'capabilities'=>$caps,'marketplaceResults'=>true,
            'marketplaceEditing'=>empty($item['removed'])
                &&MarketplaceStockJob::allowed($this->db,MarketplaceStockPilot::load(),$company)];
    }
}

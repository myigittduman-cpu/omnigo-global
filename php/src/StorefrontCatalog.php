<?php
declare(strict_types=1);
namespace Omnigo;

/** Yalnız seçili mağazanın stok kartları; pazaryerine istek veya yazma yapılmaz. */
final class StorefrontCatalog
{
    public function __construct(private Database $db){}
    public function listing(int $company,string $query='',int $page=0):array
    {
        if(mb_strlen($query)>180||$page<0||$page>10000)Http::fail(400,'Ürün aramasını kontrol edin.');
        $data=(new InventoryRead($this->db))->productPage($company,$query,$page,'all','',10);
        return ['items'=>array_map(fn($row)=>$this->card($company,$row),$data['rows']),
            'total'=>$data['total'],'page'=>$data['page'],'pageSize'=>10,'hasMore'=>($data['page']+1)*10<$data['total']];
    }
    private function card(int $company,array $row):array
    {
        $key=$row['product_key'];
        return ['key'=>$key,'sku'=>$row['sku'],'title'=>$row['title'],
            'imageUrl'=>InventoryImages::url($company,$key,$row['image_url']??'')];
    }
    public function selected(int $company,array $products,bool $strict=true):array
    {
        $items=[];
        foreach($products as $product){
            $key=$product['key'];
            $row=$this->db->one('SELECT * FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
            $available=$row&&trim($row['sku'])!==''&&!(new InventoryVisibility($this->db))->removed($company,$key)
                &&InventoryStockCard::primaryKey($this->db,$company,$key)===$key;
            if(!$available){
                if($strict)Http::fail(409,'Seçilen ürün artık bu mağazada kullanılabilir değil. Ürün seçimini yenileyin.');
                $items[]=['key'=>$key,'sku'=>'—','title'=>'Kullanılamayan ürün','imageUrl'=>'','priceCents'=>$product['priceCents'],'available'=>false];continue;
            }
            $items[]=[...$this->card($company,$row),'priceCents'=>$product['priceCents'],'available'=>true];
        }
        return $items;
    }
}

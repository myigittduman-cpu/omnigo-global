<?php
declare(strict_types=1);
namespace Omnigo;

/** An XML preview confirms existing cards and never writes catalog or stock data. */
final class InventorySupplierXmlPreview
{
    public function __construct(private Database $db){}

    public function compare(int $company,mixed $input):array
    {
        if(!is_array($input)||!array_is_list($input)||count($input)<1||count($input)>50)
            throw new \InvalidArgumentException('Karşılaştırmak için 1 ile 50 XML satırı seçin.');
        $rows=[];$counts=[];
        foreach($input as $entry){
            if(!$entry instanceof \stdClass)throw new \InvalidArgumentException('XML satırı geçersiz.');
            $sku=Validation::text($entry->sku??'','Stok kodu',180,true);
            $barcode=Validation::text($entry->barcode??'','Barkod',32,true);
            $code=InventoryLiveSkuIdentity::normalize($sku);
            $rows[]=[$sku,$barcode,$code];
            if($code!=='')$counts[$code]=($counts[$code]??0)+1;
        }
        $identity=new InventorySkuIdentity($this->db);
        return array_map(function(array $row)use($company,$identity,$counts){
            [$sku,$barcode,$code]=$row;
            if($code==='')return ['sku'=>$sku,'state'=>'sku_missing'];
            if($counts[$code]>1)return ['sku'=>$sku,'state'=>'duplicate_sku'];
            $key=$identity->catalogKey($company,$sku);
            if($key===null)return ['sku'=>$sku,'state'=>'card_missing'];
            if($this->db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=? AND product_key=?',[$company,$key]))
                return ['sku'=>$sku,'state'=>'card_removed'];
            $card=$this->db->one('SELECT title,sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
            $source=InventoryBarcodeIdentity::barcode($barcode);
            if(!$card)return ['sku'=>$sku,'state'=>'card_missing'];
            $current=InventoryBarcodeIdentity::barcode($card['barcode']);
            $state=$barcode!==''&&($source===''||$current!==''&&InventoryBarcodeIdentity::code($source)!==InventoryBarcodeIdentity::code($current))?'barcode_conflict':'matched';
            return ['sku'=>$sku,'state'=>$state,'title'=>$card['title'],'cardSku'=>$card['sku']];
        },$rows);
    }
}

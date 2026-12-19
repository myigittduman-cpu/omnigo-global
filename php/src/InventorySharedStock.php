<?php
declare(strict_types=1);
namespace Omnigo;

/** A tenant-owned manual overlay; catalogue snapshots remain immutable source facts. */
final class InventorySharedStock
{
    public function __construct(private Database $db){}
    public function forKeys(int $company,array $keys):array
    {
        if(!$keys)return [];
        $in=implode(',',array_fill(0,count($keys),'?'));$result=[];
        $common=new InventoryCommonStock($this->db);
        if($common->enabled($company)){
            $result=array_fill_keys($keys,['marketplaceOnly'=>true]);
            $rows=$this->db->all('SELECT * FROM '.InventoryCommonStock::TABLE.' WHERE company_id=? AND observed_after>=?
                AND next_run<>? AND product_key IN ('.$in.')',[$company,$common->oldestMovement(),PHP_INT_MAX,...$keys]);
            foreach($common->withDetails($company,$rows) as $row)if(isset($row['verified_base']))$result[$row['product_key']]['verifiedStock']=['base'=>(int)$row['verified_base'],
                'quantity'=>(int)$row['verified_base']+(int)$row['movement'],'movements'=>$common->movements($row)];
            return $result;
        }
        foreach($this->db->all('SELECT * FROM inventory_shared_stock WHERE company_id=? AND product_key IN ('.$in.')',[$company,...$keys]) as $row)$result[$row['product_key']]=$row;
        return $result;
    }
    private static function matchesSync(array $offers,array $stock): bool
    {
        $reported=[];
        foreach($offers as $offer){
            if($offer['health']!=='current'||$offer['quantity']===null)return false;
            $provider=$offer['provider'];
            $expected=$stock['base']+($stock['movements'][$provider]['delta']??0);
            if(!in_array($offer['quantity'],[$expected,$stock['quantity']],true))return false;
            $reported[$provider]=true;
        }
        return !array_diff_key($stock['movements'],$reported);
    }

    public static function calculate(array $snapshots,array $manual=[]):array
    {
        $selection=InventoryReferenceStock::resolve($snapshots);$reference=$selection['reference'];
        $base=$reference!==null?(int)$reference['quantity']:(!$snapshots&&isset($manual['manual_quantity'])?(int)$manual['manual_quantity']:null);
        $adjustment=(int)($manual['adjustment']??0);$quantity=$base===null?null:$base+$adjustment;
        $allCurrent=$snapshots&&!array_filter($snapshots,static fn($source)=>($source['health']??'')!=='current'||$source['quantity']===null);
        if(!empty($manual['marketplaceOnly'])){
            $eligible=array_values(array_filter($snapshots,static fn(array $offer):bool=>
                ($offer['catalogPresent']??true)&&(($offer['saleActive']??null)!==false||($offer['saleState']??null)==='depleted')));
            $market=InventoryReferenceStock::resolve($eligible);
            $reference=$market['reference'];
            $quantity=$market['different']||$reference===null?null:(int)$reference['quantity'];
            $verified=$eligible&&!array_filter($eligible,static fn(array $offer):bool=>
                ($offer['health']??'')!=='current'||$offer['quantity']===null);
            $synchronizing=false;
            $stock=$manual['verifiedStock']??null;
            if($market['different']&&$stock&&$stock['quantity']>=0&&self::matchesSync($eligible,$stock)){
                $quantity=$stock['quantity'];
                $synchronizing=true;
            }
            return ['quantity'=>$quantity,'stockQuantity'=>$quantity,'storeQuantity'=>null,'totalQuantity'=>$quantity,
                'verifiedTotalQuantity'=>$verified?$quantity:null,'marketplaceQuantity'=>$quantity,'marketplaceReference'=>$market['different']?null:$reference,
                'marketplaceStockDifferent'=>$market['different'],'marketplaceStockSynchronizing'=>$synchronizing,
                'marketplaceHealth'=>$verified?'current':'unverified',
                'sourceVersion'=>null,'critical'=>$quantity===0];
        }
        $verified=(!$snapshots||($allCurrent&&!$selection['different']))?$quantity:null;
        $sourceVersion=$base===null?null:hash('sha256',json_encode([$reference['provider']??'manual',$reference['sku']??'', $base],JSON_THROW_ON_ERROR));
        return ['quantity'=>$quantity,'stockQuantity'=>$quantity,'storeQuantity'=>null,'totalQuantity'=>$quantity,'verifiedTotalQuantity'=>$verified,
            'marketplaceQuantity'=>$reference===null?null:(int)$reference['quantity'],'marketplaceReference'=>$reference,'marketplaceStockDifferent'=>$selection['different'],
            'marketplaceHealth'=>$reference!==null?($selection['different']?'reference':'current'):($snapshots?'unverified':'unlinked'),
            'sourceVersion'=>$sourceVersion,'critical'=>$verified!==null&&$verified<=0];
    }
}

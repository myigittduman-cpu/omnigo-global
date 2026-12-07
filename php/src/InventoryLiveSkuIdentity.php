<?php
declare(strict_types=1);
namespace Omnigo;

/** SKU ownership is scoped to a store. The saved keys preserve existing product references. */
final class InventoryLiveSkuIdentity
{
    public const POLICY='inventoryStockCodeIdentity';
    public const VERSION=2;

    public function __construct(private Database $db,private int $company){}

    public static function load(Database $db,int $company):self
    {
        return new self($db,$company);
    }

    public static function normalize(string $sku):string
    {
        return mb_strtoupper(trim($sku),'UTF-8');
    }

    public static function skuKey(string $sku):string
    {
        return hash('sha256','stock-code-v2:'.self::normalize($sku));
    }

    /** Old PTT variant snapshots sometimes placed the barcode in the SKU field. */
    public static function listingSku(string $provider,string $remoteId,string $sku):string
    {
        return $provider==='PTT AVM'&&str_contains($remoteId,':')&&trim($sku)===substr($remoteId,strpos($remoteId,':')+1)
            ?'':trim($sku);
    }

    public function key(string $sku):string
    {
        $hash=self::skuKey($sku);
        $primary=InventoryStockCard::primaryProductSql($this->db);
        if($this->db->one("SELECT product_key FROM inventory_products p WHERE p.company_id=? AND p.product_key=? AND $primary",[$this->company,$hash]))return $hash;
        return (new InventorySkuIdentity($this->db))->catalogKey($this->company,$sku)??$hash;
    }

    public function alignedCatalogueKey(string $sku,string $barcode):?string
    {
        $barcode=InventoryProductMatch::barcode($barcode);
        if($barcode==='')return null;
        $primary=InventoryStockCard::productKeySql($this->db,'p',includeOrderMatches:false);
        $cards=$this->db->all("SELECT p.sku,p.barcode,$primary card_key FROM inventory_products p
            WHERE p.company_id=? AND UPPER(TRIM(p.sku))=? AND p.product_key<>$primary",
            [$this->company,self::normalize($sku)]);
        $keys=[];
        foreach($cards as $card){
            if(self::normalize($card['sku'])===self::normalize($sku)&&InventoryProductMatch::barcode($card['barcode'])===$barcode)
                $keys[$card['card_key']]=true;
        }
        return count($keys)===1?array_key_first($keys):null;
    }

    public function alignedIdefixOffer(string $listing,string $sku,string $model,string $barcode):?string
    {
        $path='$.'.self::POLICY.'.idefixOffers."'.$listing.'"';
        $row=$this->db->one('SELECT JSON_EXTRACT(payload,?) offer FROM company_profiles WHERE company_id=?',[$path,$this->company]);
        $offer=json_decode($row['offer']??'null',true,32,JSON_THROW_ON_ERROR);
        if(!is_array($offer)||$offer['sku']!==self::normalize($sku))return null;
        if(($model!==''&&$offer['model']!==self::normalize($model))
            ||($barcode!==''&&$offer['barcode']!==InventoryBarcodeIdentity::code($barcode)))
            throw new \DomainException('Eşleştirilen idefix ilanının model veya barkod bilgisi değişti.');
        return $offer['target'];
    }

    public static function pendingKey(string $provider,string $source):string
    {
        return hash('sha256','pending-stock-code:'.$provider.':'.$source);
    }

    public static function confirmedSql():string
    {
        return "l.remote_id NOT LIKE 'order-sku:%' AND TRIM(l.sku)<>''";
    }

    public function pendingListings():array
    {
        return array_map(static fn(array $row)=>['provider'=>$row['provider'],'count'=>(int)$row['n']],
            $this->db->all("SELECT provider,COUNT(*) n FROM inventory_listings WHERE company_id=?
                AND remote_id NOT LIKE 'order-sku:%' AND TRIM(sku)='' GROUP BY provider ORDER BY provider",[$this->company]));
    }

    public function resolveOrder(array $line):?string
    {
        if(isset($line['lineKey'])){
            $prior=$this->db->one('SELECT product_key FROM inventory_balances WHERE company_id=? AND provider=? AND line_key=?',
                [$this->company,$line['provider'],$line['lineKey']]);
            if($prior)return $prior['product_key'];
        }
        $sku=trim($line['sellerStockCode']??$line['sku']);
        if($sku==='')throw new \DomainException('Siparişin stok kodu doğrulanamadı.');
        $key=$this->key($sku);
        if(!$this->db->one('SELECT product_key FROM inventory_products WHERE company_id=? AND product_key=?',[$this->company,$key])){
            $keys=[];
            foreach($this->db->all("SELECT product_key,sku FROM inventory_listings WHERE company_id=? AND provider=?
                AND UPPER(TRIM(sku))=? AND remote_id NOT LIKE 'order-sku:%'",
                [$this->company,$line['provider'],self::normalize($sku)]) as $offer){
                if(self::normalize($offer['sku'])===self::normalize($sku))$keys[$offer['product_key']]=true;
            }
            return count($keys)===1?array_key_first($keys):null;
        }
        return InventoryStockCard::primaryKey($this->db,$this->company,$key);
    }
}

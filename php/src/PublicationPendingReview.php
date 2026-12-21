<?php
declare(strict_types=1);
namespace Omnigo;

/** Reuse a complete seller catalogue for pending reviews, never for approval or a new send. */
final class PublicationPendingReview
{
    public function __construct(private Database $db){}

    /** @return array{version:int,at:int,pairs:array<string,string>}|null */
    public function snapshot(int $company,int $now):?array
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company||!InventoryWorkflow::enabled($this->db,$company)
            ||!IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_jobs','last_success'))return null;
        $provider='ciceksepeti';
        $proof=MarketplaceStockJob::directCatalogRead($this->db,$company,$provider,$now);
        if(!$proof['complete'])return null;
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,$provider);
        if(!$version||!DirectListingRoutes::approved($this->db,$company,$provider,$version))return null;
        $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',
            [DirectMarketplaceSyncAdapter::stateKey($company,$provider,'stock')]);
        $state=json_decode($row['preference_value']??'{}',true,64,JSON_THROW_ON_ERROR);
        $at=$proof['startedAt'];
        if(($state['connectionVersion']??null)!==$version||($state['catalogPassStartedAt']??null)!==$at||
            ($state['catalogFullCoverage']??null)!==true||!is_int($at)||$at>$now||$at<=$now-1800||
            !is_array($state['catalogPending']??null))return null;
        $pairs=[];$seen=[];
        foreach($state['catalogPending'] as $item){
            $sku=$item['sku']??null;$code=$item['barcode']??null;
            if(!is_string($sku)||!is_string($code)||trim($sku)===''||trim($code)===''||
                isset($pairs[$sku])||isset($seen[$code]))return null;
            $pairs[$sku]=$code;
            $seen[$code]=true;
        }
        return compact('version','at','pairs');
    }

    public static function matches(array $snapshot,array $row,array $payload):bool
    {
        $sku=$payload['sku']??null;
        return $row['state']==='waiting'&&$row['receipt']!==''&&(int)$row['created']<$snapshot['at']&&
            (int)$row['connection_version']===$snapshot['version']&&is_string($sku)&&
            ($snapshot['pairs'][$sku]??null)===$row['barcode']&&($payload['barcode']??null)===$row['barcode'];
    }

    /** A successful Pazarama batch can have a zero UUID. Bind its pending review to the exact seller SKU and barcode. */
    public static function pazaramaReviewIdentity(array $payload,string $receipt):?array
    {
        $sku=$payload['product']['stockCode']??null;
        $barcode=$payload['barcode']??null;
        if(!is_string($sku)||trim($sku)===''||!is_string($barcode)||trim($barcode)===''||
            ($payload['product']['Code']??null)!==$barcode)return null;
        return compact('sku','barcode','receipt');
    }

    /** Only extend reads of a request already acknowledged by this connection. */
    public static function acknowledged(string $provider,array $payload,string $receipt):bool
    {
        if($provider==='pazarama'&&isset($payload['_pzPendingIdentity'])){
            $expected=self::pazaramaReviewIdentity($payload,$receipt);
            $known=$payload['_pzPendingIdentity'];
            return $expected!==null&&is_array($known)&&($known['sku']??null)===$expected['sku']&&
                ($known['barcode']??null)===$expected['barcode']&&($known['receipt']??null)===$receipt;
        }
        if(trim($receipt)==='')return false;
        return match($provider){
            'hepsiburada'=>!empty($payload['_hbConnection'])&&($payload['_hbAcceptedReceipt']??null)===$receipt,
            'n11'=>!empty($payload['_n11Review']['productId'])&&($payload['_n11Review']['receipt']??null)===$receipt,
            'pazarama'=>($payload['_pzPendingReceipt']??null)===$receipt,
            default=>false,
        };
    }

    /** Only postpone already due polls. Never take over active leases or change a receipt. */
    public function refresh(int $company,int $now):int
    {
        $snapshot=$this->snapshot($company,$now);
        if(!$snapshot||!$snapshot['pairs'])return 0;
        $where="company_id=? AND provider='ciceksepeti' AND connection_version=? AND state='waiting' AND due<=? AND created<?";
        $args=[$company,$snapshot['version'],$now,$snapshot['at']];
        $rows=$this->db->run("SELECT barcode,product_key,created,receipt,connection_version,state,payload,due FROM marketplace_publications
            WHERE $where ORDER BY due,barcode LIMIT 500",$args);
        $matched=[];
        while($row=$rows->fetch()){
            try{$payload=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);}
            catch(\JsonException){continue;}
            if(is_array($payload)&&self::matches($snapshot,$row,$payload))
                $matched[]=[$row['barcode'],$row['product_key'],$row['receipt'],$row['due']];
        }
        $count=0;
        foreach(array_chunk($matched,40) as $chunk){
            $bind=implode(' OR ',array_fill(0,count($chunk),'(barcode=? AND product_key=? AND receipt=? AND due=?)'));
            $count+=$this->db->run("UPDATE marketplace_publications SET due=? WHERE $where AND ($bind)",
                [$snapshot['at']+1800,...$args,...array_merge(...$chunk)])->rowCount();
        }
        return $count;
    }
}

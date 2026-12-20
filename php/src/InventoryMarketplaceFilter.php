<?php
declare(strict_types=1);
namespace Omnigo;

/** Restricts catalogue results before counting/pagination; never changes source stocks. */
final class InventoryMarketplaceFilter
{
    public static function label(string $provider): string
    {
        $provider=trim($provider);
        if ($provider==='') return '';
        foreach (InventoryCatalogPage::LABELS as $key=>$label) {
            if ($provider===$key || $provider===$label) return $label;
        }
        throw new \InvalidArgumentException('Pazaryeri seçimini kontrol edin.');
    }

    public static function where(Database $db,int $company,string $provider,string $filter): array
    {
        [$where,$params]=self::listingWhere($db,$company,$provider,$filter);
        return $params?["EXISTS (SELECT 1 FROM inventory_listings ml WHERE $where)",$params]:['1=1',[]];
    }

    public static function listingWhere(Database $db,int $company,string $provider,string $filter):array
    {
        $label=self::label($provider);
        if($label==='')return ['1=1',[]];

        $code=array_search($label,InventoryCatalogPage::LABELS,true);
        $where="ml.company_id=p.company_id AND ml.provider=? AND ml.remote_id NOT LIKE 'order-sku:%' AND ml.product_key=p.product_key";
        $params=[$label];
        $pass=in_array($filter,['removed','catalog-removed'],true)?null:self::verifiedPassStart($db,$company,$code);
        if($pass!==null){
            $where.=' AND ml.observed_at>=?';
            $params[]=gmdate('Y-m-d\TH:i:s',$pass);
        }
        if(in_array($filter,['stocked','depleted'],true)){
            $cutoff=gmdate('Y-m-d\TH:i:s',time()-1800);
            $where.=" AND ml.observed_at>=? AND EXISTS (SELECT 1 FROM inventory_catalog_jobs cj
                WHERE cj.company_id=ml.company_id AND cj.provider=? AND cj.last_success>=? AND COALESCE(cj.error,'')='')";
            array_push($params,$cutoff,$code,$cutoff);
            $where.=$filter==='stocked'
                ?" AND ml.source_quantity>0 AND JSON_EXTRACT(ml.evidence,'$.saleActive')=1"
                :" AND ml.source_quantity=0";
        }
        return [$where,$params];
    }

    public static function verifiedPassStart(Database $db,int $company,string $provider):?int
    {
        if(isset(DirectMarketplaceTransfers::LABELS[$provider])){
            $direct=MarketplaceStockJob::directCatalogRead($db,$company,$provider,time());
            if($direct['lastVerifiedStart']!==null)return $direct['lastVerifiedStart'];
        }
        $row=$db->one('SELECT started_at,completed_at FROM inventory_catalog_verified_passes WHERE company_id=? AND provider=?',[$company,$provider]);
        $start=(int)($row['started_at']??0);
        $emptyProof=self::verifiedEmptyStart($db,$company,$provider);
        if($start<=$emptyProof||$start<=0||(int)$row['completed_at']<$start)return $emptyProof?:null;
        // Only a separate tenant-scoped export can corroborate a listing endpoint's empty response.
        $label=InventoryCatalogPage::LABELS[$provider];
        $seen=$db->one("SELECT 1 FROM inventory_listings WHERE company_id=? AND provider=?
            AND remote_id NOT LIKE 'order-sku:%' AND observed_at>=? LIMIT 1",
            [$company,$label,gmdate('Y-m-d\TH:i:s',$start)]);
        return $seen?$start:($emptyProof?:null);
    }

    private static function verifiedEmptyStart(Database $db,int $company,string $provider):int
    {
        if($provider==='pazarama'){
            $job=$db->one("SELECT last_success FROM inventory_catalog_jobs WHERE company_id=? AND provider='pazarama'",[$company]);
            $finished=strtotime($job['last_success']??'');
            return $finished===false?0:((new InventoryProgress($db))->verifiedPazaramaEmptyPass($company,$finished)??0);
        }
        if(!in_array($provider,['koctas','mediamarkt'],true))return 0;
        $path='$.'.InventoryLiveSkuIdentity::POLICY.'.emptyCatalogues.'.$provider.'.observedAt';
        $row=$db->one('SELECT JSON_EXTRACT(payload,?) checked_at FROM company_profiles WHERE company_id=?',[$path,$company]);
        return (int)($row['checked_at']??0);
    }

    public static function presentWhere(array $cutoffs,string $alias):array
    {
        $conditions=[];$params=[];
        foreach($cutoffs as $label=>$started){
            $conditions[]="($alias.provider<>? OR $alias.observed_at>=?)";
            array_push($params,$label,gmdate('Y-m-d\TH:i:s',$started));
        }
        return [$conditions?' AND '.implode(' AND ',$conditions):'', $params];
    }

    public static function catalogVisibility(Database $db,array $cutoffs,bool $archived,bool $fileCenter,?int $company=null):array
    {
        if(!$cutoffs)return [$archived?' AND 1=0':'',[]];
        [$present,$params]=self::presentWhere($cutoffs,'listing');
        $sku=InventoryStockCard::productKeySql($db,'manual');
        if($fileCenter&&$company!==null){
            // A card disappears only when all of its real offers are stale and it has no manual record.
            $missing="p.product_key IN (
                SELECT listing.product_key FROM inventory_listings listing
                WHERE listing.company_id=? AND listing.provider<>'Shopify'
                    AND listing.remote_id<>'' AND listing.remote_id NOT LIKE 'order-sku:%'
                GROUP BY listing.product_key HAVING MAX(CASE WHEN 1=1 $present THEN 1 ELSE 0 END)=0
            ) AND p.product_key NOT IN (SELECT $sku FROM inventory_manual_products manual WHERE manual.company_id=?)";
            return [$archived?" AND ($missing)":" AND NOT ($missing)",[$company,...$params,$company]];
        }
        $matches="listing.company_id=p.company_id AND listing.product_key=p.product_key
            AND listing.remote_id<>'' AND listing.remote_id NOT LIKE 'order-sku:%'";
        if($fileCenter)$matches.=" AND listing.provider<>'Shopify'";
        $missing="EXISTS (SELECT 1 FROM inventory_listings listing WHERE $matches)
            AND NOT EXISTS (SELECT 1 FROM inventory_listings listing WHERE $matches $present)
            AND NOT EXISTS (SELECT 1 FROM inventory_manual_products manual WHERE manual.company_id=p.company_id AND $sku=p.product_key)";
        return [$archived?" AND ($missing)":" AND NOT ($missing)",$params];
    }

    public static function cutoffs(Database $db,int $company,array $labels):array
    {
        $result=[];
        foreach(array_unique($labels) as $label){
            $provider=array_search($label,InventoryCatalogPage::LABELS,true);
            if($provider===false)continue;
            $start=self::verifiedPassStart($db,$company,$provider);
            if($start!==null)$result[$label]=$start;
        }
        return $result;
    }
}

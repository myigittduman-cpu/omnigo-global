<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only marketplace snapshots. Shared stock is never summed across listings. */
final class InventorySourceStock
{
    public function __construct(private Database $db){}

    /** Legacy Koçtaş catalogue references carry metadata, never a seller offer. Alias l is inventory_listings. */
    public static function excludeCatalogOnlySql(Database $db):string
    {
        $placeholder=$db->mysql()
            ? "l.remote_id REGEXP '^catalog-koctas:[0-9a-f]{64}$'"
            : "l.remote_id GLOB 'catalog-koctas:".str_repeat('[0-9a-f]',64)."'";
        return "NOT (l.provider='Koçtaş' AND l.source_quantity IS NULL AND $placeholder)";
    }

    /** Apply the same evidence rules to the File Center page count and its displayed offers. */
    public static function fileCenterOfferSql(Database $db):string
    {
        $flag=static function(string $field)use($db):string{
            $value="JSON_EXTRACT(l.evidence,'$.$field')";
            return $db->mysql()?"JSON_UNQUOTE($value)":"CAST($value AS TEXT)";
        };
        $identity=$flag('identityVerified');
        $deleted=$flag('deleted');
        $removed=$flag('catalogRemoved');
        // Older imports have no identity flag. An explicit rejection always takes precedence.
        return "TRIM(l.remote_id)<>'' AND TRIM(l.sku)<>'' AND l.observed_at<?
            AND (l.source_quantity IS NULL OR l.source_quantity BETWEEN 0 AND 100000000)
            AND (CASE WHEN JSON_VALID(l.evidence) THEN
                COALESCE($identity,'true') IN ('true','1')
                AND COALESCE($deleted,'false') IN ('false','0')
                AND COALESCE($removed,'false') IN ('false','0')
            ELSE 0 END)";
    }

    public function forKeys(int $company,array $keys,bool $includeOfferPrice=false,?array $onlyListings=null,bool $includeCataloguePresence=false,bool $includeContent=false,bool $includeVerifiedPazaramaSale=false,bool $includeIdentifiers=false,bool $preserveListingKeys=false,bool $fileCenter=false):array
    {
        if(!$keys)return [];
        $in=implode(',',array_fill(0,count($keys),'?'));$params=[$company];$result=[];
        $jobs=[];foreach($this->db->all('SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=?',[$company]) as $job)$jobs[InventoryCatalogPage::LABELS[$job['provider']]??$job['provider']]=$job;
        $offers=self::excludeCatalogOnlySql($this->db);
        if($fileCenter){
            $offers.=' AND '.self::fileCenterOfferSql($this->db);
            $params[]=gmdate('Y-m-d\TH:i:s',time()+301);
        }
        array_push($params,...$keys);
        $rows=$this->db->all("SELECT l.product_key,l.provider,l.listing_key,l.remote_id,l.sku,l.source_quantity,l.observed_at,l.evidence,p.title FROM inventory_listings l LEFT JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key WHERE l.company_id=? AND l.provider<>'Shopify' AND l.remote_id NOT LIKE 'order-sku:%' AND $offers AND l.product_key IN (".$in.')',$params);
        $cutoffs=$includeCataloguePresence?InventoryMarketplaceFilter::cutoffs($this->db,$company,array_column($rows,'provider')):[];
        $includeTeknosa=$includeIdentifiers&&in_array('Teknosa',array_column($rows,'provider'),true)
            &&(new InventoryStatusCoverage($this->db))->teknosaConnected($company);
        $now=time();
        $pazaramaSaleStart=null;
        if($includeVerifiedPazaramaSale&&in_array('Pazarama',array_column($rows,'provider'),true)){
            $proof=(new IntegrationImportCatalogSummary($this->db))->sources($company,['pazarama'],$now)['pazarama'];
            if($proof['state']==='verified')$pazaramaSaleStart=$proof['startedAt'];
        }
        foreach($rows as $row){
            $id=$row['provider'].':'.$row['listing_key'];
            if($onlyListings!==null&&!isset($onlyListings[$id]))continue;
            $job=$jobs[$row['provider']]??[];
            $observedAt=strtotime($row['observed_at']);
            $fresh=$observedAt>=$now-1800&&strtotime($job['last_success']??'')>=$now-1800;
            $health=!empty($job['error'])?'error':(!$fresh?'stale':($row['source_quantity']===null?'unknown':'current'));
            $evidence=json_decode($row['evidence'],true)?:[];
            // Retain the pool record for catalogue history, never as a shared stock source.
            if($row['provider']==='idefix'&&$row['source_quantity']===null&&isset($evidence['idefixPoolStatus']))continue;
            $sale=$evidence['saleActive']??null;
            if($fileCenter){
                if(is_bool($sale))$sale=(int)$sale;
                if(($evidence['saleState']??null)==='depleted')$sale=0;
            }
            // A general scan updates the offer without repeating its approved-sale observation.
            if($sale===null&&$fresh&&$pazaramaSaleStart!==null&&$row['provider']==='Pazarama'
                &&($evidence['identityVerified']??false)===true&&$row['remote_id']!==''&&trim($row['sku'])!==''){
                $checked=$evidence['pazaramaSaleCheckedAt']??null;
                $checkedAt=is_string($checked)?strtotime($checked):false;
                if($checkedAt!==false&&$checkedAt>=$pazaramaSaleStart&&$checkedAt<=$observedAt&&$observedAt<=$now+300)$sale=1;
            }
            $result[$row['product_key']][$id]=['provider'=>$row['provider'],'sku'=>$row['sku'],'quantity'=>$row['source_quantity']===null?null:(int)$row['source_quantity'],'observedAt'=>$row['observed_at'],'health'=>$health,'saleActive'=>$sale===1?true:($sale===0?false:null)];
            if(isset($cutoffs[$row['provider']]))$result[$row['product_key']][$id]['catalogPresent']=$observedAt>=$cutoffs[$row['provider']];
            if($includeIdentifiers&&($result[$row['product_key']][$id]['catalogPresent']??true)){
                $identifiers=InventoryMarketplaceIdentifiers::listing($row,$evidence,$includeTeknosa);
                if($identifiers!==null)$result[$row['product_key']][$id]['identifiers']=$identifiers;
            }
            if(($evidence['saleState']??null)==='depleted')$result[$row['product_key']][$id]['saleState']='depleted';
            $panel=$evidence['panelObservation']??null;
            if(is_array($panel)&&isset($panel['label'],$panel['observedAt'])){
                $snapshot=['companyId'=>$company,'provider'=>$row['provider'],'listingId'=>$row['remote_id'],
                    'sku'=>$row['sku'],'barcode'=>$row['remote_id'],'title'=>$evidence['sourceTitle']??$row['title'],
                    'quantity'=>$result[$row['product_key']][$id]['quantity']];
                $result[$row['product_key']][$id]['lastPanelCheck']=['label'=>$panel['label'],'observedAt'=>gmdate('c',$panel['observedAt']),
                    'current'=>$health==='current'&&InventoryPanelObservation::current($snapshot,$panel,time())!==null];
            }
            $idefix = IdefixStockEvidence::read($row, $evidence);
            if ($idefix !== null) $result[$row['product_key']][$id]['idefixStockCheck'] = $idefix;
            if($includeContent){
                $content=array_replace($evidence['sourceContent']??[],$evidence['metadataContent']??[]);
                $result[$row['product_key']][$id]['content']=[...$content,'title'=>$evidence['metadataTitle']??$evidence['sourceTitle']??$row['title'],
                    'brand'=>($evidence['brand']??'')?:($evidence['imageBrand']??''),'model'=>$evidence['model']??'',
                    'images'=>$content['images']??($evidence['imageCandidates']??[])];
            }
            if($includeOfferPrice){
                $price=$evidence['offerPriceCents']??null;
                $result[$row['product_key']][$id]['offerPriceCents']=is_int($price)&&$price>0?$price:null;
            }
        }
        return $preserveListingKeys?$result:array_map('array_values',$result);
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryRead
{
    public function __construct(private Database $db){}
    public function productPage(int $company,string $search='',int $page=0,string $filter='stocked',string $provider='',int $pageSize=10,string $category='',string $sort='stable',bool $fileCenter=false,string $brand='',array $stockCategories=[],array $fileCenterCoverage=[],string $fileCenterAvailability='all',?array $fileCenterCutoffs=null,bool $includeCategoryOptions=true): array
    {
        $pageSize=TablePageSize::resolve($pageSize,10);
        $page=max(0,min(100000,$page));$params=[$company];
        $filter=InventoryProductFilter::name($filter);
        $skuIdentity=InventoryLiveSkuIdentity::load($this->db,$company);
        $profile=CustomerSetupSelection::profile($this->db,$company);
        [$primarySql,$primaryParams]=InventoryStockCard::primaryProductFilter($this->db,$profile);
        $where='p.company_id=? AND '.$primarySql;
        array_push($params,...$primaryParams);
        $where.=$filter==='legacy'?" AND TRIM(p.sku)=''":" AND TRIM(p.sku)<>''";
        $settings=(new InventorySettings($this->db))->preferences($company,$profile);
        if(FiestaParasutCards::protectedStock($this->db,$company)){
            $settings['mode']='store';
            if(in_array($filter,['removed','legacy','catalog-removed'],true))$where.=' AND 1=0';
        }
        $visibilityFilter=trim($provider)!==''&&in_array($filter,['stocked','depleted'],true)?'all':$filter;
        $cutoffs=in_array($visibilityFilter,['stocked','depleted','all','catalog-removed'],true)&&($fileCenter||$settings['mode']!=='store')
            ?($fileCenter&&$fileCenterCutoffs!==null?$fileCenterCutoffs:InventoryMarketplaceFilter::cutoffs($this->db,$company,InventoryCatalogPage::LABELS)):[];
        [$filterSql,$filterParams]=InventoryProductFilter::where($company,$visibilityFilter,$settings['mode'],$cutoffs);
        $where.=' AND '.$filterSql;array_push($params,...$filterParams);
        if(in_array($visibilityFilter,['stocked','depleted','all','catalog-removed'],true)){
            [$catalogFilter,$catalogParams]=InventoryMarketplaceFilter::catalogVisibility($this->db,$cutoffs,$visibilityFilter==='catalog-removed',$fileCenter,$company);
            $where.=$catalogFilter;
            array_push($params,...$catalogParams);
        }
        if($fileCenter&&FileCenterSchema::available($this->db,FileCenterSchema::HIDDEN_PRODUCTS)){
            $where.=' AND p.product_key NOT IN (SELECT '.InventoryStockCard::productKeySql($this->db,'h').' FROM file_center_hidden_products h WHERE h.company_id=?)';
            $params[]=$company;
        }
        [$listingWhere,$listingParams]=InventoryMarketplaceFilter::listingWhere($this->db,$company,$provider,$filter);
        if($listingParams){
            $where.=' AND EXISTS (SELECT 1 FROM inventory_listings ml WHERE '.$listingWhere.')';
            array_push($params,...$listingParams);
        }
        if($stockCategories){
            $markers=implode(',',array_fill(0,count($stockCategories),'?'));
            $where.=" AND EXISTS (SELECT 1 FROM inventory_category_cards c WHERE c.company_id=p.company_id AND c.product_key=p.product_key AND c.category_key IN ($markers))";
            array_push($params,...$stockCategories);
        }
        $category=InventoryProductCategory::name($category);
        $categories=($fileCenter||!$includeCategoryOptions)?[]:InventoryProductCategory::options($this->db,$where,$params,$category);
        $from=' FROM inventory_products p';
        $positions=$sort==='stable'&&InventoryProductPosition::available($this->db);
        if($positions)$from.=' LEFT JOIN inventory_product_positions o ON o.company_id=p.company_id AND o.product_key=p.product_key';
        $brands=[];$total=null;
        $priority='';$priorityParams=[];
        if($fileCenter){
            if(!in_array($fileCenterAvailability,FileCenterProducts::AVAILABILITY,true))
                throw new \InvalidArgumentException('Dosya Merkezi stok filtresini kontrol edin.');
            [$available,$bindings]=InventorySort::fileCenterAvailable($this->db,$company,$fileCenterCoverage);
            if($fileCenterAvailability==='all'){
                if($bindings){$priority="$available DESC,";$priorityParams=$bindings;}
            }else{
                $where.=($fileCenterAvailability==='other'?' AND NOT ':' AND ')."($available)";
                array_push($params,...$bindings);
            }
            $productBrands=new InventoryProductBrands($this->db);
            $summary=$productBrands->summary($company,$where,$params,$brand);
            $brands=$summary['brands'];
            if($category===''&&trim($search)==='')$total=$summary['total'];
            if($brand!==''){
                [$brandSql,$brandParams]=$productBrands->filter($brand);
                $from.=$productBrands->joins();
                $where.=' AND '.$brandSql;
                $params=[$company,...$params,...$brandParams];
            }
        }
        if($category!==''){$where.=' AND ('.InventoryProductCategory::expression().')=?';$params[]=$category;}
        if(trim($search)!==''){
            $sourceTitle="CASE WHEN JSON_VALID(l.evidence) THEN JSON_EXTRACT(l.evidence,'$.sourceTitle') END";
            if($this->db->mysql())$sourceTitle="JSON_UNQUOTE($sourceTitle)";
            $offers=$fileCenter?'p.product_key IN (SELECT l.product_key FROM inventory_listings l WHERE l.company_id=?'
                :'EXISTS (SELECT 1 FROM inventory_listings l WHERE l.company_id=p.company_id AND l.product_key=p.product_key';
            $where.=" AND (p.title LIKE ? ESCAPE '!' OR p.sku LIKE ? ESCAPE '!' OR p.barcode LIKE ? ESCAPE '!'
                OR $offers
                    AND l.remote_id NOT LIKE 'order-sku:%' AND (l.sku LIKE ? ESCAPE '!' OR $sourceTitle LIKE ? ESCAPE '!')))";
            $term='%'.str_replace(['!','%','_'],['!!','!%','!_'],trim($search)).'%';
            array_push($params,$term,$term,$term);
            if($fileCenter)$params[]=$company;
            array_push($params,$term,$term);
        }
        $providerListings=null;
        if($listingParams){
            // Count source offers independently of the number of unique cards.
            $providerListings=(int)$this->db->one('SELECT SUM((SELECT COUNT(*) FROM inventory_listings ml WHERE '.$listingWhere.')) n'.$from.' WHERE '.$where,[...$listingParams,...$params])['n'];
        }
        $total??=(int)$this->db->one('SELECT COUNT(*) n'.$from.' WHERE '.$where,$params)['n'];
        $page=min($page,max(0,(int)ceil($total/$pageSize)-1));
        $rows=$this->db->all('SELECT p.*'.$from.' WHERE '.$where.' ORDER BY '.$priority.InventorySort::order($sort,$positions).' LIMIT '.$pageSize.' OFFSET '.($page*$pageSize),[...$params,...$priorityParams]);
        $result=compact('rows','filter','category','categories','total','page','pageSize','settings','skuIdentity','brands','providerListings');
        if($fileCenter)$result['balanceKeys']=InventoryStockCard::sourceKeys($profile,array_column($rows,'product_key'));
        return $result;
    }
    public function listing(int $company,string $search='',int $page=0,string $filter='stocked',string $provider='',int $pageSize=10,string $category='',string $sort='stable',?array $visibility=null,array $stockCategories=[]): array
    {
        ['rows'=>$rows,'filter'=>$filter,'category'=>$category,'categories'=>$categories,'total'=>$total,'page'=>$page,
            'pageSize'=>$pageSize,'settings'=>$settings,'skuIdentity'=>$skuIdentity,'providerListings'=>$providerListings]
            =$this->productPage($company,$search,$page,$filter,$provider,$pageSize,$category,$sort,stockCategories:$stockCategories);
        $items=$this->items($company,$rows,$settings,$filter,$visibility);
        $initialImport=(new InventoryInitialImport($this->db))->status($company);
        $job=$this->db->one('SELECT enabled,last_success,error FROM inventory_jobs WHERE company_id=?',[$company]);
        $catalogs=array_map(static fn($c)=>['provider'=>$c['provider'],'providerLabel'=>InventoryCatalogPage::LABELS[$c['provider']]??$c['provider'],
            'lastSuccess'=>$c['last_success'],'error'=>$c['error']],$this->db->all("SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=? AND provider<>'shopify' ORDER BY provider",[$company]));
        $providers=[...InventoryCatalogPage::SUPPORTED,...array_intersect(array_keys(DirectMarketplaceTransfers::LABELS),array_column($catalogs,'provider'))];
        return ['filter'=>$filter,'category'=>$category,'categories'=>$categories,'settings'=>$settings,'initialImport'=>$initialImport,'metadata'=>InventoryMetadataQueue::status($this->db,$company),'progress'=>(new InventoryProgress($this->db))->status($company),'providers'=>array_map(fn($p)=>InventoryCatalogPage::LABELS[$p],$providers),'pendingProducts'=>(new InventoryProductState($this->db))->pending($company),'catalogs'=>$catalogs,'items'=>$items,'total'=>$total,'page'=>$page,'pageSize'=>$pageSize,'imagesEnabled'=>true,'sync'=>['enabled'=>(bool)($job['enabled']??false),'lastSuccess'=>$job['last_success']??null,'error'=>$job['error']??null],'issues'=>(int)$this->db->one('SELECT COUNT(*) n FROM inventory_issues WHERE company_id=?',[$company])['n'],
            'skuOnly'=>true,'pendingSkuListings'=>$skuIdentity->pendingListings(),'providerListings'=>$providerListings];
    }

    /** Kesin mağaza/ürün okumasında mevcut liste görünümü ve stok hesabı korunur. */
    public function productDetail(int $company,string $key,?array $visibility=null,bool $allowRemoved=false):array
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
        $key=InventoryStockCard::primaryKey($this->db,$company,$key);
        $visibilityPolicy=new InventoryVisibility($this->db);$removed=$visibilityPolicy->removed($company,$key);
        if($removed&&!$allowRemoved)$visibilityPolicy->requireVisible($company,$key);
        $row=$this->db->one('SELECT * FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
        if(!$row)throw new \OutOfBoundsException('Ürün bu mağazada bulunamadı.');
        $settings=(new InventorySettings($this->db))->preferences($company);
        return ['items'=>$this->items($company,[$row],$settings,$removed?'removed':'all',$visibility,true,includeContent:true),'settings'=>$settings];
    }
    private function items(int $company,array $rows,array $settings,string $filter,?array $visibility,bool $offerPrices=false,bool $includeContent=false):array
    {
        $keys=array_column($rows,'product_key');$listings=[];$stats=[];$storeSales=[];$pending=[];
        if($keys){
            foreach($this->db->all("SELECT product_key FROM inventory_commands WHERE company_id=? AND state='pending'",[$company]) as $command)$pending[$command['product_key']]=true;
            $in=implode(',',array_fill(0,count($keys),'?'));
            foreach($this->db->all('SELECT * FROM inventory_listings WHERE company_id=? AND product_key IN ('.$in.')',[$company,...$keys]) as $row)$listings[$row['product_key']][]=$row;
            $statistics=new InventoryStatistics($this->db);
            $stats=$statistics->forKeys($company,$keys,$visibility);
            $storeSales=$statistics->storeSalesForKeys($company,$keys,$visibility['returns']??true);
        }
        $marketplaceStocks=(new InventorySourceStock($this->db))->forKeys($company,$keys,$offerPrices,
            includeCataloguePresence:true,includeContent:$includeContent,includeVerifiedPazaramaSale:true,includeIdentifiers:true);
        $availability=(new InventoryMarketplaceAvailability($this->db))->forProducts($company,$rows,$marketplaceStocks,$stats);
        $sharedStocks=$settings['mode']==='horoz'?(new InventorySharedStock($this->db))->forKeys($company,$keys):[];
        $prices=(new InventoryPurchasePrices($this->db))->forKeys($company,$keys);
        $items=[];$states=(new InventoryProductState($this->db))->forKeys($company,$keys);$settings=(new InventorySettings($this->db))->preferences($company);
        foreach($rows as $row){
            $sources=[];$verified=true;
            foreach($listings[$row['product_key']]??[] as $source){$evidence=json_decode($source['evidence'],true,32,JSON_THROW_ON_ERROR);$sources[]=['sourceKey'=>$source['provider'].':'.$source['listing_key'],...$evidence];$verified=$verified&&!empty($evidence['identityVerified']);}
            // No retrospective continuity is implied by collected snapshots.
            $eligibility=InventoryCatalogEligibility::evaluate($sources,false,new \DateTimeImmutable('now',new \DateTimeZone('Europe/Istanbul')));
            $snapshots=$marketplaceStocks[$row['product_key']]??[];$quantity=$row['quantity']===null?null:(int)$row['quantity'];
            $visibleSnapshots=$filter==='removed'?$snapshots:array_values(array_filter($snapshots,static fn(array $stock):bool=>($stock['catalogPresent']??true)!==false));
            $identifiers=InventoryMarketplaceIdentifiers::ordered($visibleSnapshots);
            foreach($visibleSnapshots as $index=>$stock)unset($visibleSnapshots[$index]['identifiers']);
            $items[]=['key'=>$row['product_key'],'title'=>$row['title'],'sku'=>$row['sku'],'barcode'=>$row['barcode'],'imageUrl'=>InventoryImages::url($company,$row['product_key'],$row['image_url']),'quantity'=>$quantity,'version'=>(int)$row['version'],'removed'=>$filter==='removed','pending'=>isset($pending[$row['product_key']]),'updated'=>$row['updated'],'eligibility'=>$eligibility,'identityVerified'=>$verified,'storeSales'=>$storeSales[$row['product_key']]??0,'markets'=>$stats[$row['product_key']]??[],'marketplaceStocks'=>$visibleSnapshots,'marketplaceIdentifiers'=>$identifiers,'marketplaceAvailability'=>$availability[$row['product_key']]??[],'listedOn'=>InventoryStockCard::providers($visibleSnapshots),...($states[$row['product_key']]??[]),...($prices[$row['product_key']]??['purchasePriceCents'=>null,'purchasePriceVersion'=>0]),...InventoryTotals::calculate($settings['mode'],$quantity,$visibleSnapshots,$sharedStocks[$row['product_key']]??[])];
        }
        return $items;
    }
}

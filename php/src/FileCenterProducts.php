<?php
declare(strict_types=1);
namespace Omnigo;

/** Reads confirmed catalogue and order snapshots without scheduling marketplace work. */
final class FileCenterProducts
{
    private const MAX_AGE = 1800;
    public const AVAILABILITY = ['stocked','other','all'];

    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null,
        private ?FiestaParasutInventory $warehouse=null) {}

    public function listing(int $company,int $page,string $query='',string $sort='stable',string $brand='',bool $showPurchasePrice=false,string $availability='all',bool $showIdentifiers=false,int $pageSize=10): array
    {
        if(FiestaParasutCards::protectedStock($this->db,$company)){
            return $this->warehousePage($page,$query,$sort,$brand,$showPurchasePrice,$availability,$showIdentifiers,$pageSize);
        }
        // Use one request-local verification boundary for options, cards and their status cells.
        $cutoffs = InventoryMarketplaceFilter::cutoffs($this->db,$company,InventoryCatalogPage::LABELS);
        $coverage = $this->coverage($company, time(), $cutoffs);
        $stock = (new InventoryRead($this->db))->productPage($company, $query, $page, filter: 'all', pageSize: $pageSize,
            sort: $sort, fileCenter: true, brand: $brand, fileCenterCoverage: $coverage,
            fileCenterAvailability: $availability, fileCenterCutoffs: $cutoffs);
        $rows = $stock['rows'];
        $keys = array_column($rows, 'product_key');
        $snapshots = (new InventorySourceStock($this->db))->forKeys($company, $keys, includeOfferPrice: true,
            includeVerifiedPazaramaSale: true, includeIdentifiers: $showIdentifiers, fileCenter: true);
        $byMarketplace = array_column($coverage, null, 'name');
        $verified = [];
        foreach ($snapshots as $key => $sources) {
            foreach ($sources as $source) {
                $marketplace = $byMarketplace[$source['provider']] ?? null;
                if (!empty($marketplace['ready']) && trim($source['sku']) !== ''
                    && strtotime($source['observedAt']) >= strtotime($marketplace['since'])) {
                    $verified[$key][] = $source;
                }
            }
        }
        $statuses = (new InventoryMarketplaceAvailability($this->db))->forProducts($company, $rows, $verified, [], $coverage, $cutoffs);
        $prices = $this->lastPrices($company, $keys, $stock['balanceKeys']);
        $purchasePrices=$showPurchasePrice?(new InventoryPurchasePrices($this->db))->forKeys($company,$keys):[];
        $orders = $this->latestOrderNumbers($company, $keys, $stock['balanceKeys']);
        $items = [];
        foreach ($rows as $row) {
            $key = $row['product_key'];
            $status = array_column($statuses[$key] ?? [], 'status', 'provider');
            $sources = [];
            foreach ($verified[$key] ?? [] as $source) $sources[$source['provider']][] = $source;
            $markets = [];
            foreach ($coverage as $provider) {
                $name = $provider['name'];
                $current = $sources[$name] ?? [];
                $offer = self::offerPrice($current);
                $currentStatus = $status[$name] ?? 'unknown';
                $markets[$name] = [
                    'status'=>self::marketStatus($provider['ready'], $currentStatus, $current),
                    'listed'=>$current !== [],
                    ...($offer !== null ? ['priceCents'=>$offer, 'priceSource'=>'catalogue']
                        : ($prices[$key][$name] ?? ['priceCents'=>null, 'priceSource'=>null])),
                ];
            }
            $items[] = ['key'=>$key, 'name'=>$row['title'], 'sku'=>$row['sku'], 'barcode'=>$row['barcode'],
                'imageUrl'=>InventoryImages::url($company, $key, $row['image_url']), 'markets'=>$markets,
                'latestOrderNumber'=>$orders[$key] ?? null,
                ...($showIdentifiers?['marketplaceIdentifiers'=>InventoryMarketplaceIdentifiers::ordered($verified[$key]??[])]:[]),
                ...($showPurchasePrice?['purchasePriceCents'=>$purchasePrices[$key]['purchasePriceCents']??null]:[])];
        }
        return ['items'=>$items, 'providers'=>$coverage, 'brands'=>$stock['brands'],
            'total'=>$stock['total'], 'page'=>$stock['page'], 'pageSize'=>$stock['pageSize'],
            'showPurchasePrice'=>$showPurchasePrice];
    }

    /** Warehouse stock is physical. No marketplace quantity, offer price or sale state is inferred. */
    private function warehousePage(int $page,string $query,string $sort,string $brand,bool $showPurchasePrice,
        string $availability,bool $showIdentifiers,int $pageSize):array
    {
        $sort=InventorySort::name($sort);
        $pageSize=TablePageSize::resolve($pageSize,10);
        if(!in_array($availability,self::AVAILABILITY,true))throw new \InvalidArgumentException('Dosya Merkezi stok filtresini kontrol edin.');
        $base=['parasut'=>true,'pageSize'=>$pageSize,'showPurchasePrice'=>$showPurchasePrice,'brands'=>[]];
        try{
            $source=$this->warehouse??FiestaParasutInventory::local();
            $snapshot=$source->enabled(4)?$source->snapshot():[];
        }catch(\Throwable){
            $snapshot=[];
        }
        if(!FiestaParasutInventory::current($snapshot,time())){
            return $base+['aged'=>true,'page'=>0,'total'=>0,'items'=>[],'providers'=>[]];
        }
        $providers=[];
        foreach([(new CustomerMarketplaces($this->db))->listing(4),
            (new DirectMarketplaceConnections($this->db,$this->directStore))->listing(4)] as $stores){
            foreach($stores as $store){
                if(!$store['selected']||!$store['configured']||!empty($store['hidden'])||$store['provider']==='shopify'
                    ||!in_array($store['name'],InventoryCatalogPage::LABELS,true))continue;
                $providers[$store['name']]=['name'=>$store['name'],'ready'=>false,'checkedAt'=>null,'complete'=>false];
            }
        }
        $rows=$this->warehouseRows($snapshot['rows'],$query,$availability,$sort,$brand);
        $total=count($rows);
        $page=max(0,min($page,(int)ceil($total/$pageSize)-1));
        $rows=array_slice($rows,$page*$pageSize,$pageSize,true);
        $links=$rows?FiestaParasutInventory::links($this->db,$snapshot,array_keys($providers),array_keys($rows)):[];
        [$prices,$orders]=$this->warehouseOrders($rows);
        $items=[];
        foreach($rows as $key=>$row){
            $markets=$codes=[];
            foreach($providers as $name=>$provider){
                $match=$links[$key][$name]??null;
                $markets[$name]=['status'=>$match?'code_matched':'unmatched','listed'=>false]
                    +($prices[$key][$name]??['priceCents'=>null,'priceSource'=>null]);
                if($showIdentifiers&&$match)$codes[]=['provider'=>$name,'sku'=>$match['sku'],'barcode'=>null,'ean'=>null,'gtin'=>null,'catalogId'=>null];
            }
            $items[]=['key'=>$key,'name'=>$row['title'],'sku'=>$row['sku'],'barcode'=>$row['barcode'],'imageUrl'=>'',
                'warehouseQuantity'=>$row['quantity'],'markets'=>$markets,'latestOrderNumber'=>$orders[$key]??null,
                ...($showIdentifiers?['marketplaceIdentifiers'=>$codes]:[]),
                ...($showPurchasePrice?['purchasePriceCents'=>$snapshot['prices'][$key]['purchaseCents']??null]:[])];
        }
        return $base+['aged'=>false,'page'=>$page,'total'=>$total,'items'=>$items,'providers'=>array_values($providers)];
    }

    private function warehouseRows(array $cards,string $query,string $availability,string $sort,string $brand):array
    {
        $index=FiestaParasutInventory::skuIndex($cards);
        $hidden=FileCenterSchema::available($this->db,FileCenterSchema::HIDDEN_PRODUCTS)
            ?array_fill_keys(array_column($this->db->all('SELECT product_key FROM file_center_hidden_products WHERE company_id=4'),'product_key'),true):[];
        $query=mb_strtoupper(trim($query));
        $rows=[];
        foreach($cards as $key=>$card){
            if(isset($hidden[$key])||($index[$card['sku']]??null)!==$key||$key!==$card['key'])continue;
            if($brand!==''&&$brand!==InventoryProductBrands::UNKNOWN)continue;
            if($query!==''&&!str_contains(mb_strtoupper(implode(' ',[$card['sku'],$card['title'],$card['barcode']])),$query))continue;
            $quantity=$card['inWarehouse']&&is_int($card['quantity'])?$card['quantity']:null;
            $stocked=$quantity>0;
            if($availability!=='all'&&$stocked!==($availability==='stocked'))continue;
            $rows[$key]=['quantity'=>$quantity,'stocked'=>$stocked]+$card;
        }
        uasort($rows,static function(array $a,array $b)use($sort):int{
            if($a['stocked']!==$b['stocked'])return $b['stocked']<=>$a['stocked'];
            if(in_array($sort,['name_asc','name_desc'],true)&&($byName=strnatcasecmp($a['title'],$b['title']))!==0)
                return $sort==='name_desc'?-$byName:$byName;
            return strnatcasecmp($a['sku'],$b['sku'])?:strcmp($a['key'],$b['key']);
        });
        return $rows;
    }

    /** Historical identities may supply an order number and paid unit price only. */
    private function warehouseOrders(array $rows):array
    {
        if(!$rows)return [[],[]];
        $skus=array_column($rows,'key','sku');
        $bySku=[];
        foreach($this->db->all('SELECT product_key,sku FROM inventory_products WHERE company_id=4 AND sku IN ('.self::placeholders($skus).')',
            array_keys($skus)) as $row){
            if(isset($skus[$row['sku']])&&!isset($rows[$row['product_key']]))$bySku[$row['sku']][]=$row['product_key'];
        }
        $keys=array_keys($rows);
        $legacy=[];
        foreach($bySku as $sku=>$matches)if(count($matches)===1)$keys[]=$legacy[$skus[$sku]]=$matches[0];
        $sources=InventoryStockCard::sourceKeys(CustomerSetupSelection::profile($this->db,4),$keys);
        $prices=$this->lastPrices(4,$keys,$sources);
        $orders=$this->latestOrderNumbers(4,$keys,$sources);
        foreach($legacy as $key=>$prior){
            $prices[$key]=($prices[$key]??[])+($prices[$prior]??[]);
            $orders[$key]??=$orders[$prior]??null;
        }
        return [$prices,$orders];
    }

    private function coverage(int $company, int $now, array $cutoffs): array
    {
        $cutoff = $now - self::MAX_AGE;
        $jobs = $this->db->all('SELECT provider,last_success,error FROM inventory_catalog_jobs WHERE company_id=?', [$company]);
        $jobs = array_column($jobs, null, 'provider');
        $channelRecords = array_column($this->db->all("SELECT kind,updated FROM records WHERE company_id=?
            AND (kind LIKE 'integration_%' OR kind LIKE 'catalog_fault_%')", [$company]), 'updated', 'kind');
        $coverage = [];
        foreach ((new CustomerMarketplaces($this->db))->listing($company) as $store) {
            if (!$store['selected'] || !$store['configured'] || !in_array($store['provider'], InventoryCatalogPage::SUPPORTED, true)) continue;
            $job = $jobs[$store['provider']] ?? [];
            $checked = $job['last_success'] ?? null;
            $started = $cutoffs[InventoryCatalogPage::LABELS[$store['provider']]] ?? null;
            $completed = strtotime($checked ?? '');
            $connected = strtotime($channelRecords['integration_'.$store['provider']] ?? '') ?: 0;
            if($store['provider']==='pazarama'&&$started===null&&$completed!==false){
                $started=(new InventoryProgress($this->db))->verifiedPazaramaEmptyPass($company,$completed);
            }
            // Keep the last completed scan while the next batch is in progress.
            $complete = $started !== null && $started >= $now - 7200
                && $completed >= $now - 3600 && $completed <= $now && $started <= $completed;
            $ready = empty($job['error']) && !isset($channelRecords['catalog_fault_'.$store['provider']])
                && $completed >= $connected && $completed <= $now+300 && ($complete || $completed >= $cutoff);
            $coverage[] = ['name'=>$store['name'], 'ready'=>$ready, 'checkedAt'=>$checked,
                'since'=>gmdate('c', max($connected, $complete ? $started : $cutoff)), 'complete'=>$complete && $started >= $connected];
        }
        $connections=new DirectMarketplaceConnections($this->db,$this->directStore);
        foreach($connections->listing($company) as $store){
            if($store['provider']==='shopify'||!$store['selected']||!$store['configured']||$store['hidden'])continue;
            $job=$jobs[$store['provider']]??[];
            $checked=$job['last_success']??null;
            $proof=MarketplaceStockJob::directCatalogRead($this->db,$company,$store['provider'],$now);
            $coverage[]=['name'=>$store['name'],'ready'=>$proof['state']==='verified',
                'checkedAt'=>$checked,'since'=>gmdate('c',$proof['cutoffAt']??$cutoff),'complete'=>$proof['complete']];
        }
        return $coverage;
    }

    private function lastPrices(int $company, array $keys, array $sourceKeys): array
    {
        if (!$keys) return [];
        $placeholders = self::placeholders($keys);
        $sources=$sourceKeys?'AND b.product_key IN ('.self::placeholders($sourceKeys).')':'';
        $card = InventoryStockCard::productKeySql($this->db,'b');
        $rows = $this->db->all("SELECT target,provider,invoice_cents,ordered,placed_at FROM (
            SELECT $card target,b.provider,b.invoice_cents,b.ordered,b.placed_at,
              ROW_NUMBER() OVER (PARTITION BY $card,b.provider
                ORDER BY b.placed_at DESC,b.sequence_no DESC,b.line_key DESC) price_rank
            FROM inventory_balances b
            WHERE b.company_id=? $sources AND $card IN ($placeholders)
              AND b.invoice_cents>0 AND b.ordered-b.cancelled-b.returned>0 AND b.placed_at<>''
            ) sales WHERE sales.price_rank=1", [$company, ...$sourceKeys, ...$keys]);
        $prices = [];
        foreach ($rows as $row) {
            $prices[$row['target']][$row['provider']] = [
                'priceCents'=>(int)round((int)$row['invoice_cents'] / (int)$row['ordered']),
                'priceSource'=>'sale',
            ];
        }
        return $prices;
    }

    private function latestOrderNumbers(int $company, array $keys, array $sourceKeys): array
    {
        if (!$keys) return [];
        $placeholders = self::placeholders($keys);
        $sources=$sourceKeys?'AND b.product_key IN ('.self::placeholders($sourceKeys).')':'';
        $card = InventoryStockCard::productKeySql($this->db, 'b');
        $visible = MarketplaceVisibility::sql('b.provider');
        $placed = $this->db->mysql()
            ? "CASE WHEN RIGHT(b.placed_at,1)='Z' THEN CAST(REPLACE(LEFT(b.placed_at,LENGTH(b.placed_at)-1),'T',' ') AS DATETIME(6))
                ELSE CONVERT_TZ(CAST(REPLACE(LEFT(b.placed_at,LENGTH(b.placed_at)-6),'T',' ') AS DATETIME(6)),RIGHT(b.placed_at,6),'+00:00') END"
            : 'julianday(b.placed_at)';
        $rows = $this->db->all("SELECT target, order_number FROM (
            SELECT $card target, b.order_number,
                ROW_NUMBER() OVER (PARTITION BY $card
                    ORDER BY $placed DESC, b.sequence_no DESC, b.provider, b.line_key DESC) order_rank
            FROM inventory_balances b
            WHERE b.company_id=? $sources AND $card IN ($placeholders) AND $visible
                AND b.order_number<>'' AND b.placed_at<>'' AND b.ordered>0
            ) orders WHERE order_rank=1", [$company, ...$sourceKeys, ...$keys]);
        return array_map('strval', array_column($rows, 'order_number', 'target'));
    }

    private static function marketStatus(bool $ready, string $status, array $sources): string
    {
        if (!$ready) return 'awaiting';
        // A verified zero quantity still rules out a sale when the channel omits the sale flag.
        if ($status === 'unknown' && $sources && !array_filter($sources, static fn(array $s): bool => $s['quantity'] !== 0)) {
            return 'out_of_stock';
        }
        if ($status !== 'active') return $status;
        foreach ($sources as $source) {
            if ($source['saleActive'] === true && $source['quantity'] > 0) return 'active';
        }
        foreach ($sources as $source) {
            if ($source['saleActive'] === true && $source['quantity'] === null) return 'unknown_stock';
        }
        return 'out_of_stock';
    }

    private static function offerPrice(array $sources): ?int
    {
        $offers = array_filter($sources, static fn(array $source): bool =>
            $source['saleActive'] !== false && $source['offerPriceCents'] !== null);
        $amounts = array_unique(array_column($offers, 'offerPriceCents'));
        return count($amounts) === 1 ? reset($amounts) : null;
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}

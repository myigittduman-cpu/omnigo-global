<?php
declare(strict_types=1);
namespace Omnigo;

/** Active offers grouped by the stock card assigned from their exact seller SKU. */
final class ActiveMarketplaceListings
{
    private const SALE_PROVIDERS=['hepsiburada','n11','koctas','pttavm','trendyol'];
    public function __construct(private Database $db,private bool $automaticStock=false,private bool $confirmedPazaramaZero=false) {}

    public function page(int $company,string $query,string $provider,int $page,int $pageSize=15): array
    {
        $pageSize=TablePageSize::resolve($pageSize,15);
        $read=function()use($company,$query,$provider,$page,$pageSize){
            $scope=$this->scope($company);
            $empty=['items'=>[],'providers'=>[],'total'=>0,'page'=>0,'pageSize'=>$pageSize];
            if(!$scope)return $empty;
            [$from,$params]=$scope;
            $providers=array_column($this->db->all('SELECT DISTINCT l.provider '.$from.' ORDER BY l.provider',$params),'provider');
            if(!$providers)return $empty;
            $card=$this->cardKey();$filtered=$from;$filterParams=$params;
            if($provider!==''){$filtered.=' AND l.provider=?';$filterParams[]=$provider;}
            if($query!==''){
                $filtered.=" AND (l.sku LIKE ? ESCAPE '!' OR ".$this->title()." LIKE ? ESCAPE '!' OR cp.sku LIKE ? ESCAPE '!' OR cp.title LIKE ? ESCAPE '!')";
                $term='%'.str_replace(['!','%','_'],['!!','!%','!_'],$query).'%';
                array_push($filterParams,$term,$term,$term,$term);
            }
            $total=(int)$this->db->one('SELECT COUNT(DISTINCT '.$card.') n '.$filtered,$filterParams)['n'];
            $page=max(0,min($page,(int)ceil($total/$pageSize)-1));
            if(!$total)return [...$empty,'providers'=>$providers];
            $keys=array_column($this->db->all('SELECT '.$card.' card_key '.$filtered.' GROUP BY '.$card
                .' ORDER BY MIN(l.provider),MIN(l.sku),card_key LIMIT '.$pageSize.' OFFSET '.($page*$pageSize),$filterParams),'card_key');
            $slots=implode(',',array_fill(0,count($keys),'?'));
            $rows=$this->db->all($this->columns().$from.' AND '.$card.' IN ('.$slots.') ORDER BY l.provider,l.listing_key',[...$params,...$keys]);
            $targets=(new ActiveMarketplaceListingTargets($this->db))->forRows($company,$rows,$scope[2]);
            $groups=[];
            foreach($rows as $i=>$row){
                $target=$targets[$i]??null;
                if($target!==null)unset($target['remoteId'],$target['catalogSku']);
                $evidence=json_decode($row['evidence']??'{}',true);
                $title='';
                foreach([$row['title'],$evidence['metadataTitle']??'',$row['product_title']] as $candidate){
                    $candidate=trim((string)$candidate);
                    if($candidate!==''&&strcasecmp($candidate,$row['sku'])!==0&&!str_starts_with($candidate,'Stok kodu:')){
                        $title=$candidate;break;
                    }
                }
                $groups[$row['card_key']][]=['key'=>$row['listing_key'],'provider'=>$row['provider'],'sku'=>$row['sku'],'title'=>$title,
                    'priceCents'=>is_int($evidence['offerPriceCents']??null)?$evidence['offerPriceCents']:null,
                    'imageUrl'=>InventoryImages::url($company,$row['card_key'],$row['image_url']??''),
                    'cardSku'=>$row['card_sku'],'cardTitle'=>$row['card_title'],'linked'=>$row['card_key']!==$row['product_key'],
                    'quantity'=>self::quantity($row),'observedAt'=>$row['observed_at'],'writeTarget'=>$target];
            }
            $items=[];
            foreach($keys as $key)$items[]=$this->card($key,$groups[$key]);
            return compact('items','providers','total','page')+['pageSize'=>$pageSize];
        };
        return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
    }

    private function card(string $key,array $offers): array
    {
        $first=$offers[0];
        $providers=InventoryStockCard::providers($offers);
        $target=array_values(array_filter(array_column($offers,'writeTarget')))[0]??null;
        $mixedQuantity=(bool)array_filter($offers,static fn($offer)=>$offer['quantity']!==$first['quantity']);
        $mixedPrice=(bool)array_filter($offers,static fn($offer)=>$offer['priceCents']!==$first['priceCents']);
        $sku=$first['cardSku']?:$first['sku'];
        $title=count($offers)>1||$first['linked']?trim((string)$first['cardTitle']):'';
        if($title===''||strcasecmp($title,$sku)===0||str_starts_with($title,'Stok kodu:')){
            $title=array_values(array_filter(array_column($offers,'title')))[0]??'';
        }
        unset($first['cardTitle'],$first['cardSku'],$first['linked']);
        return [...$first,'key'=>$key,'cardKey'=>$key,'providers'=>$providers,'offerCount'=>count($offers),'writeTarget'=>$target,
            'sku'=>$sku,'title'=>$title,'imageUrl'=>array_values(array_filter(array_column($offers,'imageUrl')))[0]??null,
            'quantity'=>$mixedQuantity?null:$first['quantity'],'mixedQuantity'=>$mixedQuantity,
            'priceCents'=>$mixedPrice?null:$first['priceCents'],'mixedPrice'=>$mixedPrice,
            'observedAt'=>max(array_column($offers,'observedAt'))];
    }

    public function writableTarget(int $company,string $productKey,string $listingKey,?string $provider=null): ?array
    {
        if(!preg_match('/^[0-9a-f]{64}$/D',$productKey)||!preg_match('/^[0-9a-f]{64}$/D',$listingKey))return null;
        foreach($this->targets($company,$productKey,'l.product_key',$provider!==null) as $target){
            if($target['key']===$listingKey&&($provider===null||$target['provider']===$provider))return $target;
        }
        return null;
    }

    public function writableProductTargets(int $company,string $productKey): array
    {
        return $this->targets($company,$productKey,'l.product_key');
    }

    public function writableCardTargets(int $company,string $cardKey): array
    {
        return $this->targets($company,$cardKey,$this->cardKey(),true);
    }

    public function cardProviders(int $company,string $key): array
    {
        $scope=$this->scope($company);
        if(!$scope)return [];
        [$from,$params]=$scope;
        return array_column($this->db->all('SELECT DISTINCT l.provider '.$from.' AND '.$this->cardKey().'=?',[...$params,$key]),'provider');
    }

    private function targets(int $company,string $productKey,string $keyColumn,bool $channelScoped=false): array
    {
        if(!preg_match('/^[0-9a-f]{64}$/D',$productKey))return [];
        $scope=$this->scope($company);
        if(!$scope)return [];
        [$from,$params]=$scope;
        $rows=$this->db->all($this->columns().$from.' AND '.$keyColumn.'=? ORDER BY l.provider,l.listing_key',[...$params,$productKey]);
        return array_values((new ActiveMarketplaceListingTargets($this->db))->forRows($company,$rows,$scope[2],$channelScoped,$this->automaticStock,$this->confirmedPazaramaZero));
    }

    public static function quantity(array $row): ?int
    {
        $quantity=filter_var($row['source_quantity'],FILTER_VALIDATE_INT);
        return $quantity!==false&&$quantity>=0&&$quantity<=100000000?$quantity:null;
    }

    private function title(): string
    {
        $source="JSON_EXTRACT(l.evidence,'$.sourceTitle')";
        if($this->db->mysql())$source="JSON_UNQUOTE($source)";
        // Older catalog rows can lack a source title. A manually entered name is local to inventory.
        return "COALESCE(NULLIF(TRIM(CASE WHEN JSON_VALID(l.evidence) THEN $source END),''),CASE WHEN m.product_key IS NULL THEN NULLIF(TRIM(p.title),'') END,l.sku)";
    }

    private function columns(): string
    {
        return "SELECT l.listing_key,l.product_key,p.product_key local_product,l.provider,l.sku,l.remote_id,l.source_quantity,l.observed_at,l.evidence,"
            ."COALESCE(NULLIF(cp.image_url,''),p.image_url) image_url,p.title product_title,cp.sku card_sku,"
            ."cp.title card_title,".$this->cardKey().' card_key,'.$this->title().' title ';
    }

    private function cardKey(): string{return 'l.product_key';}

    private function scope(int $company): ?array
    {
        $now=time();
        $summary=new IntegrationImportCatalogSummary($this->db);
        $providers=self::SALE_PROVIDERS;
        if(MarketplaceProviderWrites::idefixApproved($this->db,$company)||
            ($this->automaticStock&&IdefixStockGrant::approved($this->db,$company)))$providers[]='idefix';
        if(MarketplaceStockJob::pazaramaEnabled($this->db,MarketplaceStockPilot::load(),$company))$providers[]='pazarama';
        $sources=$summary->sources($company,$providers,$now);
        foreach(array_keys(MarketplaceStockJob::DIRECT_WRITES) as $provider)
            $sources[$provider]=MarketplaceStockJob::directCatalog($this->db,$company,$provider,$now);
        $windows=[];$params=[$company];$cutoffs=[];
        foreach($sources as $key=>$source){
            if($source['state']!=='verified')continue;
            $windows[]='(l.provider=? AND l.observed_at>=?)';
            $label=InventoryCatalogPage::LABELS[$key];
            $cutoffs[$label]=gmdate('Y-m-d\TH:i:s',$source['cutoffAt']??max($source['startedAt'],$now-1800));
            array_push($params,$label,$cutoffs[$label]);
        }
        if(!$windows)return null;
        $writeEligible="JSON_EXTRACT(l.evidence,'$.stockWriteEligible')";
        $writeEligible=$this->db->mysql()?"JSON_UNQUOTE($writeEligible)='true'":"$writeEligible=1";
        $from=' FROM inventory_listings l LEFT JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key'
            .' LEFT JOIN inventory_manual_products m ON m.company_id=l.company_id AND m.product_key=l.product_key'
            .' LEFT JOIN inventory_products cp ON cp.company_id=l.company_id AND cp.product_key='.$this->cardKey()
            ." WHERE l.company_id=? AND l.remote_id<>'' AND p.product_key IS NOT NULL AND TRIM(l.sku)<>'' AND l.remote_id NOT LIKE 'order-sku:%' AND (".implode(' OR ',$windows).')'
            ." AND l.observed_at<=? AND ((".$summary->saleExpression('?').")=1 OR (l.provider='Koçtaş' AND JSON_VALID(l.evidence) AND $writeEligible))"
            .' AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=l.company_id AND r.product_key IN (l.product_key,'.$this->cardKey().'))';
        $params[]=gmdate('Y-m-d\TH:i:s\Z',$now+300);
        $params[]=$cutoffs['Pazarama']??'9999-12-31T23:59:59';
        // Compare explicit test markers; a real product mentioning a testing feature remains eligible.
        foreach(['l.sku',$this->title()] as $field){
            $marker="REPLACE(LOWER(TRIM($field)),'Ü','ü')";
            $from.=" AND $marker NOT IN ('deneme','test','demo','deneme ürünü','test ürünü','demo ürün','demo ürünü','test product')"
                ." AND $marker NOT LIKE 'deneme-%' AND $marker NOT LIKE 'test-%' AND $marker NOT LIKE 'deneme ürün%' AND $marker NOT LIKE 'test ürün%'";
        }
        return [$from,$params,$cutoffs];
    }
}

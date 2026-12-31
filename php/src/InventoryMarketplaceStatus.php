<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only projection of attached seller offers. Never use order prices or guessed identifiers. */
final class InventoryMarketplaceStatus
{
    public function __construct(private Database $db,private ?DirectMarketplaceStore $directStore=null){}

    public function listing(int $company,array $input):array
    {
        $single=self::selectedKey($input['key']??'');
        $export=($input['export']??'')==='xlsx';
        if($export&&($single!==null||($input['presence']??'')==='')){
            throw new \InvalidArgumentException('Excel için ilan karşılaştırması seçin.');
        }
        if($single!==null&&($input['resolveAlias']??'')==='1'){
            // Only a read-only detail refresh may follow a previously open card after a merge.
            $resolved=InventoryStockCard::primaryKey($this->db,$company,$single);
            $result=$this->read($company,'','all',0,'',$resolved,includeTeknosa:true);
            $result['resolvedKey']=$result['items'][0]['key']??null;
            return $result;
        }
        if($single!==null)return $this->read($company,'','all',0,'',$single,includeTeknosa:true);
        $page=filter_var($input['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);
        $query=$input['query']??'';
        $provider=$input['provider']??'';
        $filter=$input['filter']??'all';
        $presence=$input['presence']??'';
        $target=$input['target']??'';
        if(!in_array($presence,['','all','missing','present','review'],true)||!is_string($target)||($presence===''&&$target!=='')){
            throw new \InvalidArgumentException('İlan görünümünü ve hedef pazaryerini kontrol edin.');
        }
        if($page===false||!is_string($query)||mb_strlen($query)>120||!is_string($provider)||!in_array($filter,['all','active','closed'],true)){
            throw new \InvalidArgumentException('Pazaryeri, arama, durum veya sayfa bilgisini kontrol edin.');
        }
        return $this->read($company,trim($provider),$filter,$page,self::search($query),includeTeknosa:true,
            pageSize:TablePageSize::resolve($input['pageSize']??null,10),presence:$presence,target:trim($target),export:$export);
    }

    /** Seller offers, not stock-card totals. A missing local card must not hide a verified listing. */
    public function products(int $company,array $input,bool $showPrices):array
    {
        return $this->sellerProducts($company,$input,$showPrices,false);
    }

    /** Verify the entire active seller set, never an individual write or a closed offer. */
    public function activePricesMatch(int $company,string $provider):bool
    {
        if(!in_array($provider,['mediamarkt','teknosa'],true)
            ||(new UpcomingPayoutStore($this->db))->fiesta()!==$company)return false;
        try{
            $result=$this->sellerProducts($company,['provider'=>DirectMarketplaceTransfers::LABELS[$provider]],false,true);
            return $result['ready']&&$result['complete']&&$result['total']>0&&$result['unverifiedCount']===0;
        }catch(\InvalidArgumentException){
            // A disconnected or hidden seller cannot provide a readback.
            return false;
        }
    }

    /** Internal-only batch. Never take this filter from the public product request. */
    public function simulationProducts(int $company,string $provider,array $listingKeys):array
    {
        if(!$listingKeys||count($listingKeys)>50)throw new \InvalidArgumentException('En fazla 50 ilan seçin.');
        foreach($listingKeys as $key){
            if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \InvalidArgumentException('Geçersiz ilan.');
        }
        return $this->sellerProducts($company,['provider'=>$provider,'pageSize'=>50],true,false,array_values($listingKeys));
    }

    private function sellerProducts(int $company,array $input,bool $showPrices,bool $requireDigest,array $listingKeys=[]):array
    {
        $page=filter_var($input['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>100000]]);
        $pageSize=filter_var($input['pageSize']??20,FILTER_VALIDATE_INT);
        $provider=$input['provider']??'';
        $query=$input['query']??'';
        $filter=$input['filter']??'active';
        if($page===false||!in_array($pageSize,[20,50,100],true)||!is_string($query)||mb_strlen($query)>120
            ||!in_array($filter,['active','unknown'],true)||!is_string($provider)||$provider===''||$provider==='Shopify'){
            throw new \InvalidArgumentException('Pazaryeri, arama veya sayfa bilgisini kontrol edin.');
        }
        $now=time();
        $channel=(new InventoryStatusCoverage($this->db,$this->directStore))->channels($company,$now,$provider)[$provider]??null;
        if(!$channel)throw new \InvalidArgumentException('Bağlı ve görünür bir pazaryeri seçin.');
        if($requireDigest&&!isset($channel['activeOffers']))return ['ready'=>false];
        $result=compact('provider','showPrices','pageSize','filter')+array_intersect_key($channel,array_flip(['ready','complete','checkedAt']));
        if(!$channel['ready'])return $result+['items'=>[],'total'=>0,'page'=>0,'unverifiedCount'=>null];

        $query=self::search($query);
        $reviews=[];
        $aliases=InventoryStockCard::aliases(CustomerSetupSelection::profile($this->db,$company));
        $pending=$this->db->run("SELECT product_key,payload,created FROM inventory_change_events WHERE company_id=? AND state='catalog_review'",[$company]);
        while($review=$pending->fetch()){
            $code=json_decode($review['payload'],true)['provider']??'';
            if($code!==$provider&&$code!==$channel['code'])continue;
            $key=$aliases[$review['product_key']]??$review['product_key'];
            $reviews[$key]=max($reviews[$key]??0,strtotime($review['created']));
        }
        $sellerRows=InventorySourceStock::excludeCatalogOnlySql($this->db);
        $scope=$listingKeys?' AND l.listing_key IN ('.implode(',',array_fill(0,count($listingKeys),'?')).')':'';
        $rows=$this->db->run("SELECT l.product_key,l.listing_key,l.sku,l.remote_id,l.source_quantity,l.observed_at,l.evidence,p.title
            FROM inventory_listings l LEFT JOIN inventory_products p ON p.company_id=l.company_id AND p.product_key=l.product_key
            WHERE l.company_id=? AND l.provider=? AND l.source_quantity>0 AND l.remote_id NOT LIKE 'order-sku:%' AND $sellerRows$scope
            ORDER BY l.sku,l.listing_key",[$company,$provider,...$listingKeys]);
        $total=0;$unverifiedCount=0;$items=[];$last=[];
        $activeOffers=[];
        while($row=$rows->fetch()){
            $evidence=json_decode($row['evidence'],true,64);
            if(!is_array($evidence))continue;
            $offer=self::offer($row,$evidence,$channel,$now);
            $key=$aliases[$row['product_key']]??$row['product_key'];
            // A legacy card match can require review even when the seller offer itself is verified.
            // This only affects the read-only seller list, never card identity or outbound operations.
            $seller=$provider==='idefix'?($evidence['idefixSellerOffer']??null):null;
            $currentSeller=is_array($seller)&&$offer['status']==='active'
                &&($seller['id']??null)===$row['remote_id']&&$row['remote_id']===$row['sku']
                &&($seller['observedAt']??null)===$row['observed_at']
                &&($seller['quantity']??null)===$offer['quantity']
                &&isset($seller['sku'])&&$seller['sku']===($evidence['observedSellerSku']??null)
                &&$seller['sku']===($offer['identifiers']['sku']??null);
            if($currentSeller){
                $price=$seller['priceCents']??null;
                $offer['priceCents']=is_int($price)&&$price>0&&$price<=100000000000?$price:null;
            }
            // Quantity is only present for fresh, identified offers. Never promote unknown stock into an active sale.
            if(!$offer['quantity']||!in_array($offer['status'],['active','unknown'],true)
                ||(isset($reviews[$key])&&($reviews[$key]>strtotime($row['observed_at'])
                    ||(!$currentSeller&&$reviews[$key]===strtotime($row['observed_at'])))))continue;
            if($offer['status']==='unknown'&&!isset($evidence['saleActive'])&&in_array($provider,['idefix','Pazarama'],true)){
                $panel=$evidence['panelObservation']??null;
                if(is_array($panel)&&($panel['source']??null)==='merchant_panel'&&is_int($panel['observedAt']??null)&&is_string($panel['fingerprint']??null)){
                    $snapshot=['companyId'=>$company,'provider'=>$provider,'listingId'=>$row['remote_id'],'sku'=>$row['sku'],
                        'barcode'=>$row['remote_id'],'title'=>$evidence['sourceTitle']??$row['title'],'quantity'=>$offer['quantity']];
                    $state=InventoryPanelObservation::current($snapshot,$panel,$now)['status']??null;
                    if(in_array($state,['off_sale','not_listed','out_of_stock'],true))continue;
                    if($state==='on_sale')$offer['status']='active';
                }
            }
            $name=self::displayText($evidence['sourceTitle']??null,$evidence['metadataTitle']??null,$row['title']);
            if(str_starts_with($name,'Stok kodu:')){
                $name=self::displayText($evidence['metadataTitle']??null,$row['title'],$name);
            }
            $brand=self::displayText($evidence['brand']??null,$evidence['imageBrand']??null);
            if($channel['code']==='teknosa'){
                $offer['identifiers']=InventoryMarketplaceIdentifiers::capture($evidence)+[
                    'sku'=>$row['sku'],'barcode'=>self::displayText($evidence['sourceBarcode']??null),
                ];
            }
            // Do not reinstate a marketplace catalogue ID that the seller identifier policy removed.
            $barcode=self::displayCodes($offer)['barcode'];
            $sku=$offer['identifiers']['sku']??'';
            if(isset($channel['activeOffers'])&&$offer['status']==='active'){
                $activeOffers[$offer['listingKey']]=MiraklActiveOffers::signature($sku,$offer['quantity'],$offer['priceCents']??0);
            }
            if($query!==''&&!str_contains(self::search(implode(' ',[$name,$brand,$sku,$barcode])),$query))continue;
            if($offer['status']==='unknown')++$unverifiedCount;
            if($offer['status']!==$filter)continue;
            unset($offer['identifiers'],$offer['previousCodes']);
            $offer['sku']=$sku;
            if($listingKeys){
                $offer['campaign']=!empty($evidence['campaignActive'])||!empty($evidence['campaignId'])
                    ||!empty($evidence['campaignPriceCents'])||!empty($evidence['promotionActive']);
            }
            if(!$showPrices)unset($offer['priceCents']);
            // Keep at most two pages in memory, including when a refresh removes the requested page.
            if($total%$pageSize===0)$last=[];
            $last[]=$offer+compact('name','brand','barcode');
            ++$total;
            if($total===($page+1)*$pageSize)$items=$last;
        }
        if(!$items){$items=$last;$page=intdiv(max(0,$total-1),$pageSize);}
        if(!$listingKeys&&$filter==='active'&&isset($channel['activeOffers'])){
            $result['complete']=MiraklActiveOffers::matches($channel['activeOffers'],$activeOffers);
        }
        return $result+compact('items','total','page','unverifiedCount');
    }

    private static function displayText(mixed ...$values):string
    {
        foreach($values as $value)if(is_string($value)&&trim($value)!=='')return trim($value);
        return '';
    }

    public static function selectedKey(mixed $key):?string
    {
        if($key==='')return null;
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
        return $key;
    }

    public function card(int $company,string $key,bool $includeTeknosa=false):array
    {
        if(self::selectedKey($key)===null)throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
        return $this->read($company,'','all',0,'',$key,$includeTeknosa)['items'][0]??throw new \OutOfBoundsException('Stok kartı bulunamadı.');
    }

    /** Internal projection only. Public listing and exports never expose this evidence. */
    public function analysisSnapshot(int $company):array
    {
        return $this->read($company,'','all',0,'',includeTeknosa:true,presence:'all',export:true,analysis:true);
    }

    private function read(int $company,string $provider,string $filter,int $page,string $query,?string $single=null,bool $includeTeknosa=false,
        int $pageSize=10,string $presence='',string $target='',bool $export=false,bool $analysis=false):array
    {
        $now=time();
        $channels=(new InventoryStatusCoverage($this->db,$this->directStore))->channels($company,$now,includeTeknosa:$includeTeknosa);
        if($provider!==''&&!isset($channels[$provider]))throw new \InvalidArgumentException('Bağlı ve görünür bir pazaryeri seçin.');
        if($target!==''&&($target===$provider||!isset($channels[$target])))throw new \InvalidArgumentException('Kaynak dışında, bağlı ve görünür bir hedef pazaryeri seçin.');
        $compare=$presence!=='';
        $targets=$target!==''?[$target]:array_diff(array_keys($channels),[$provider]);
        $presenceCounts=['all'=>0,'missing'=>0,'present'=>0,'review'=>0];
        if($compare)foreach($channels as $name=>$channel)$channels[$name]['listingCount']=$channel['ready']?0:null;
        $profile=CustomerSetupSelection::profile($this->db,$company);
        if(FiestaParasutCards::protectedStock($this->db,$company)){
            $snapshot=FiestaParasutInventory::local()->snapshot();
            $links=FiestaParasutInventory::links($this->db,$snapshot,array_keys($channels));
            $cards=$offers=$uncertain=$matched=[];
            foreach($snapshot['rows'] as $key=>$card){
                if($card['archived']||$card['sku']===''||($single!==null&&$single!==$key))continue;
                $cards[$key]=['product_key'=>$key,'sku'=>$card['sku'],'title'=>$card['title'],'barcode'=>$card['barcode'],'image_url'=>''];
                foreach($links[$key]??[] as $label=>$target){
                    $offers[$key][$label][]=['listingKey'=>$target['listing'],'sku'=>$target['sku'],'observedAt'=>null,
                        'warehouseLink'=>true,'attached'=>true,'status'=>'unknown','quantity'=>null,'priceCents'=>null];
                }
            }
        }else{
            $cards=$this->cards($company,$profile,$single,$includeTeknosa&&isset($channels[DirectMarketplaceTransfers::LABELS['teknosa']]));
            [$offers,$uncertain,$matched]=$this->offers($company,$cards,$channels,$now,$query,InventoryStockCard::aliases($profile),$compare);
        }
        $keys=[];$unknown=[];
        foreach($cards as $key=>$card){
            $active=false;$closed=false;
            if($compare&&empty($offers[$key]))continue;
            foreach($uncertain[$key]??[] as $name=>$_)if(!isset($offers[$key][$name]))$unknown[$name]=true;
            foreach($offers[$key]??[] as $name=>$group){
                if($compare&&self::presence($group,$channels[$name],false)==='present')++$channels[$name]['listingCount'];
                $amounts=[];
                foreach($group as $offer){
                    if($offer['status']==='active')$amounts[$offer['quantity']]=true;
                    if($offer['status']==='unknown')$unknown[$name]=true;
                    if(($provider===''||$provider===$name)&&in_array($offer['status'],['closed','out_of_stock'],true))$closed=true;
                }
                if(!$amounts)continue;
                if($provider===''||$provider===$name)$active=true;
                ++$channels[$name]['activeCount'];
                if(count($amounts)>1)$channels[$name]['totalQuantity']=null;
                elseif($channels[$name]['totalQuantity']!==null)$channels[$name]['totalQuantity']+=array_key_first($amounts);
            }
            if($provider!==''&&!isset($offers[$key][$provider]))continue;
            if($filter==='active'&&!$active||$filter==='closed'&&(!$closed||$active))continue;
            if($query!==''&&!isset($matched[$key])&&!str_contains(self::search($card['title'].' '.$card['sku'].' '.$card['barcode']),$query))continue;
            if($compare){
                if($provider!==''&&self::presence($offers[$key][$provider],$channels[$provider],false)!=='present')continue;
                // A card may be missing on one channel and still need review on another.
                $matches=['all'=>true,'missing'=>false,'present'=>!empty($targets),'review'=>false];
                foreach($targets as $name){
                    $cell=self::presence($offers[$key][$name]??[],$channels[$name],isset($uncertain[$key][$name]));
                    if($cell!=='present')$matches['present']=false;
                    if($cell==='missing')$matches['missing']=true;
                    if($cell==='unknown'||$cell==='review')$matches['review']=true;
                }
                foreach($matches as $mode=>$match)if($match)++$presenceCounts[$mode];
                if(!$matches[$presence])continue;
            }
            $keys[]=$key;
        }
        $total=count($keys);
        // Export the same filtered snapshot without rereading catalogues for each page.
        if($export)$pageSize=max(1,$total);
        $page=min($page,max(0,(int)ceil($total/$pageSize)-1));
        $items=[];
        foreach(array_slice($keys,$page*$pageSize,$pageSize) as $key){
            $card=$cards[$key];$markets=[];$identifiers=[];
            foreach($channels as $name=>$channel){
                $group=$offers[$key][$name]??[];
                [$group,$other]=self::primaryOffer($group,$channel);
                if($export){
                    $cell=self::market($group,$channel['complete'],isset($uncertain[$key][$name]));
                    if($analysis&&count($group)===1&&!$other&&!empty($group[0]['attached'])&&isset($group[0]['identifiers'])){
                        $cell['source']=$group[0]['identifiers'];
                    }
                    unset($cell['offers']);
                    $cell['offerCount']=count($group);
                    $cell['presence']=self::presence($offers[$key][$name]??[],$channel,isset($uncertain[$key][$name]));
                    $markets[$name]=$cell;
                    continue;
                }
                foreach($group as $index=>$offer){
                    if(isset($offer['identifiers']))$identifiers[]=$offer['identifiers'];
                    if(isset($offer['identifiers'])&&(count($group)>1||$other))$group[$index]+=self::displayCodes($offer);
                    unset($group[$index]['identifiers'],$group[$index]['previousCodes'],$group[$index]['poolOnly'],$group[$index]['attached']);
                }
                $markets[$name]=self::market($group,$channel['complete'],isset($uncertain[$key][$name]));
                if($compare)$markets[$name]['presence']=self::presence($offers[$key][$name]??[],$channel,isset($uncertain[$key][$name]));
                if($other)$markets[$name]['otherOffers']=$other;
            }
            if($export){
                $items[]=['key'=>$key,'name'=>$card['title'],'sku'=>$card['sku'],'barcode'=>$card['barcode'],'markets'=>$markets];
                continue;
            }
            $items[]=['key'=>$key,'name'=>$card['title'],'sku'=>$card['sku'],'barcode'=>$card['barcode'],
                'marketplaceIdentifiers'=>$identifiers,
                'imageUrl'=>InventoryImages::url($company,$key,$card['image_url']),'markets'=>$markets?:new \stdClass()];
        }
        $providers=[];
        foreach($channels as $channel){
            if($channel['activeCount']===0&&(!$channel['complete']||isset($unknown[$channel['name']]))){
                $channel['activeCount']=null;
                $channel['totalQuantity']=null;
            }
            unset($channel['saleProofStart'],$channel['since'],$channel['verifiedStart']);
            $providers[]=$channel;
        }
        return ($analysis?['identityCards'=>$cards]:[])+['cardCount'=>count($cards),'providers'=>$providers,'items'=>$items,'total'=>$total,'page'=>$page,
            'pageSize'=>$pageSize,'provider'=>$provider,'filter'=>$filter]+($compare?compact('presence','target','presenceCounts'):[])
            +($export?['company'=>$company,'companyName'=>$this->db->one('SELECT name FROM companies WHERE id=?',[$company])['name']??'']:[]);
    }

    /** Presence is independent of sale state, stock quantity and price conflicts. */
    private static function presence(array $offers,array $channel,bool $uncertain):string
    {
        foreach($offers as $offer)if(!empty($offer['warehouseLink']))return 'present';
        if(!$channel['ready'])return 'unknown';
        foreach($offers as $offer)if(!empty($offer['attached']))return 'present';
        if($offers||$uncertain)return 'review';
        return $channel['complete']?'missing':'unknown';
    }

    private function cards(int $company,array $profile,?string $single,bool $includeTeknosa):array
    {
        [$primary,$params]=InventoryStockCard::primaryProductFilter($this->db,$profile);
        $positions=InventoryProductPosition::available($this->db);
        $join=$positions?'LEFT JOIN inventory_product_positions o ON o.company_id=p.company_id AND o.product_key=p.product_key':'';
        if($single!==null){$primary.=' AND p.product_key=?';$params[]=$single;}
        $hidden=array_values(array_filter(DirectMarketplaceTransfers::LABELS,
            static fn(string $provider):bool=>!DirectMarketplaceTransfers::readsCatalog($provider)||
                (!MarketplaceVisibility::visible($provider)&&!($includeTeknosa&&$provider==='teknosa')),ARRAY_FILTER_USE_KEY));
        $hiddenSlots=implode(',',array_fill(0,count($hidden),'?'));
        $rows=$this->db->all("SELECT p.product_key,p.title,p.sku,p.barcode,p.image_url FROM inventory_products p $join
            WHERE p.company_id=? AND $primary AND TRIM(p.sku)<>''
            AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)
            AND p.product_key NOT IN (SELECT l.product_key FROM inventory_listings l WHERE l.company_id=?
                GROUP BY l.product_key HAVING MAX(CASE WHEN l.provider NOT IN ($hiddenSlots) THEN 1 ELSE 0 END)=0
                AND l.product_key NOT IN (SELECT product_key FROM inventory_manual_products WHERE company_id=?))
            ORDER BY ".InventorySort::order('stable',$positions),[$company,...$params,$company,...$hidden,$company]);
        return array_column($rows,null,'product_key');
    }

    /** Walk each selected catalogue once. Similar codes can veto creation but cannot attach an offer. */
    private function offers(int $company,array $cards,array $channels,int $now,string $query,?array $aliases,bool $compare):array
    {
        if(!$cards||!$channels)return [[],[],[]];
        $offers=[];$uncertain=[];$matched=[];$identities=[];$links=[];
        foreach($cards as $key=>$card){
            $identities[self::search($card['sku'])][$key]=true;
            foreach(self::barcodes($card['barcode']) as $barcode)$identities[$barcode][$key]=true;
        }
        foreach($this->db->all('SELECT product_key,provider,source_product,state FROM inventory_links WHERE company_id=?',[$company]) as $link){
            $target=$aliases[$link['product_key']]??$link['product_key'];
            $name=$link['provider'];
            if($link['state']==='active'&&$link['source_product'])$links[$name][$link['source_product']]=$target;
            $uncertain[$target][$name]=true;
        }
        $keyExpression=$aliases===null?InventoryStockCard::productKeySql($this->db,'l'):'l.product_key';
        $sellerRows=InventorySourceStock::excludeCatalogOnlySql($this->db);
        foreach($channels as $name=>$channel){
            // The company/provider prefix of the primary key bounds each read. Process large evidence one row at a time.
            $rows=$this->db->run("SELECT $keyExpression AS product_key,l.listing_key,l.sku,l.remote_id,l.source_quantity,l.observed_at,l.evidence
                FROM inventory_listings l WHERE l.company_id=? AND l.provider=? AND $sellerRows ORDER BY l.listing_key",[$company,$name]);
            while($row=$rows->fetch()){
                $key=$links[$name][$row['product_key']]??$aliases[$row['product_key']]??$row['product_key'];
                $evidence=json_decode($row['evidence'],true,64);
                if(!is_array($evidence))$evidence=[];
                if($compare){
                    if(trim($row['remote_id'])===''||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved']))continue;
                    $observed=strtotime($row['observed_at']);
                    if($channel['complete']&&$observed!==false&&$observed<($channel['verifiedStart']??$channel['since']))continue;
                }
                $codes=[self::search($row['sku']),self::search($row['remote_id'])];
                foreach(['barcode','metadataBarcode','sourceBarcode','catalogBarcode','stockBarcode','pttGtin','pttEan'] as $field){
                    if(isset($evidence[$field])&&is_scalar($evidence[$field]))array_push($codes,...self::barcodes((string)$evidence[$field]));
                }
                foreach(array_unique($codes) as $code){
                    foreach($identities[$code]??[] as $other=>$_)if($other!==$key)$uncertain[$other][$name]=true;
                }
                if(!isset($cards[$key]))continue;
                if(str_starts_with($row['remote_id'],'order-sku:')){
                    $uncertain[$key][$name]=true;
                    continue;
                }
                if($query!==''){
                    if(is_string($evidence['sourceTitle']??null))$codes[]=self::search($evidence['sourceTitle']);
                    if(str_contains(implode(' ',$codes),$query))$matched[$key]=true;
                }
                $offer=self::offer($row,$evidence,$channel,$now);
                // A full pass may take longer than the price freshness threshold.
                if($compare)$offer['attached']=$observed!==false&&$observed>=($channel['verifiedStart']??$channel['since'])
                    &&$observed<=$now+300&&($evidence['identityVerified']??false)===true;
                if($name==='idefix'&&$offer['status']==='closed'&&$offer['quantity']===null
                    &&in_array($evidence['idefixPoolStatus']??null,InventoryCatalogPage::IDEFIX_POOL_STATES,true)){
                    $offer['poolOnly']=true;
                }
                $offers[$key][$name][]=$offer;
            }
        }
        foreach($this->db->all("SELECT product_key,payload,created FROM inventory_change_events WHERE company_id=? AND state='catalog_review'",[$company]) as $review){
            $payload=json_decode($review['payload'],true);
            $provider=$payload['provider']??'';
            if(!is_string($provider))continue;
            $key=$aliases[$review['product_key']]??$review['product_key'];
            $name=InventoryCatalogPage::LABELS[$provider]??$provider;
            $uncertain[$key][$name]=true;
            // A newly seen offer under review can still have a provisional product key.
            foreach([$payload['sku']??null,$payload['listing']??null,$payload['changes']['barcode']['after']??null] as $value){
                if(!is_scalar($value))continue;
                foreach(self::barcodes((string)$value) as $code){
                    foreach($identities[$code]??[] as $other=>$_)$uncertain[$other][$name]=true;
                }
            }
            foreach($offers[$key][$name]??[] as $index=>$offer){
                if(strtotime($review['created'])>=strtotime($offer['observedAt']??'')){
                    $offers[$key][$name][$index]=array_replace($offer,['status'=>'unknown','quantity'=>null,'priceCents'=>null]);
                    if($compare)$offers[$key][$name][$index]['attached']=false;
                }
            }
        }
        if((new MarketplacePublicationQueue($this->db))->ready()){
            foreach($this->db->all('SELECT product_key,provider,barcode FROM marketplace_publications WHERE company_id=?',[$company]) as $request){
                $name=InventoryCatalogPage::LABELS[$request['provider']]??$request['provider'];
                $uncertain[$aliases[$request['product_key']]??$request['product_key']][$name]=true;
                foreach(self::barcodes($request['barcode']) as $code){
                    foreach($identities[$code]??[] as $other=>$_)$uncertain[$other][$name]=true;
                }
            }
        }
        return [$offers,$uncertain,$matched];
    }

    private static function offer(array $row,array $evidence,array $channel,int $now):array
    {
        $observed=strtotime($row['observed_at']);
        $offer=['listingKey'=>$row['listing_key'],'sku'=>$row['sku'],'observedAt'=>$observed===false?null:gmdate('c',$observed),
            'status'=>'unknown','quantity'=>null,'priceCents'=>null];
        if(isset($channel['verifiedStart'])&&$observed!==false&&$observed<$channel['verifiedStart']){
            $offer['previousCodes']=InventoryMarketplaceIdentifiers::listing(['provider'=>$channel['name']]+$row,$evidence,$channel['code']==='teknosa');
        }
        if(!$channel['ready']||$observed===false||$observed<$channel['since']||$observed>$now+300
            ||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved'])||($evidence['identityVerified']??false)!==true
            ||trim($row['sku'])===''||trim($row['remote_id'])==='')return $offer;
        $offer['identifiers']=InventoryMarketplaceIdentifiers::listing(['provider'=>$channel['name']]+$row,$evidence,$channel['code']==='teknosa');
        $quantity=$row['source_quantity']===null?null:(int)$row['source_quantity'];
        if($quantity!==null&&($quantity<0||$quantity>100000000))return $offer;
        $sale=$evidence['saleActive']??null;
        if(is_bool($sale))$sale=(int)$sale;
        if($sale===null&&isset($channel['saleProofStart'])&&is_string($evidence['pazaramaSaleCheckedAt']??null)){
            $checked=strtotime($evidence['pazaramaSaleCheckedAt']);
            if($checked!==false&&$checked>=$channel['saleProofStart']&&$checked<=$observed&&$observed>=$now-1800)$sale=1;
        }
        $price=$evidence['offerPriceCents']??null;
        $offer['priceCents']=is_int($price)&&$price>0&&$price<=100000000000&&!isset($evidence['observedSellerSku'])?$price:null;
        $offer['quantity']=$quantity;
        $offer['status']=match(true){
            ($evidence['saleState']??null)==='depleted'=>'out_of_stock',
            $sale===0=>'closed',
            $quantity===0=>'out_of_stock',
            $sale===1&&$quantity>0=>'active',
            default=>'unknown',
        };
        return $offer;
    }

    private static function displayCodes(array $offer):array
    {
        $codes=$offer['identifiers']??$offer['previousCodes']??[];
        return ['catalogId'=>$codes['catalogId']??null,'barcode'=>$codes['gtin']??$codes['ean']??$codes['barcode']??null];
    }

    /** Group only the display. Remote listing IDs and stock operations remain separate. */
    private static function primaryOffer(array $offers,array $channel):array
    {
        if(count($offers)<2||!$channel['ready'])return [$offers,[]];
        $active=null;$sku=null;$gtin=null;$other=[];
        foreach($offers as $offer){
            // A rejected or pending pool entry on this card is not a second seller offer.
            if(!empty($offer['poolOnly'])&&$offer['status']==='closed'){
                $other[]=array_intersect_key($offer,array_flip(['sku','status','quantity','priceCents','observedAt']))+self::displayCodes($offer);
                continue;
            }
            $key=self::search($offer['sku']);
            if($key===''||($sku!==null&&$sku!==$key))return [$offers,[]];
            $sku=$key;
            $codes=$offer['identifiers']??$offer['previousCodes']??[];
            foreach(['gtin','ean','barcode'] as $field){
                $value=$codes[$field]??'';
                if(!is_string($value)||!InventoryCatalog::validGtin($value))continue;
                $value=ltrim($value,'0');
                if($gtin!==null&&$gtin!==$value)return [$offers,[]];
                $gtin=$value;
            }
            if($offer['status']==='active'){
                if($active!==null)return [$offers,[]];
                $active=$offer;
            }elseif(in_array($offer['status'],['closed','out_of_stock'],true)){
                $other[]=array_intersect_key($offer,array_flip(['sku','status','quantity','priceCents','observedAt']))+self::displayCodes($offer);
            }elseif(!isset($offer['previousCodes']))return [$offers,[]];
        }
        return $active===null?[$offers,[]]:[[$active],$other];
    }

    private static function market(array $offers,bool $complete,bool $uncertain):array
    {
        $state=['status'=>$complete&&!$uncertain?'not_found':'unknown','quantity'=>null,'priceCents'=>null,'offers'=>$offers];
        if(!$offers)return $state;
        $state['status']=$offers[0]['status'];
        foreach(['status','quantity','priceCents'] as $field){
            $values=array_unique(array_column($offers,$field),SORT_STRING);
            if(count($values)>1)$state['status']='conflict';
            elseif($field!=='status')$state[$field]=$values[0];
        }
        return $state;
    }

    private static function search(string $value):string
    {
        return mb_strtoupper(strtr(trim($value),['İ'=>'I','ı'=>'I']),'UTF-8');
    }

    private static function barcodes(string $barcode):array
    {
        $barcode=self::search($barcode);
        if($barcode==='')return [];
        $normalized=InventoryProductMatch::barcode($barcode);
        return $normalized!==''&&$normalized!==$barcode?[$barcode,$normalized]:[$barcode];
    }
}

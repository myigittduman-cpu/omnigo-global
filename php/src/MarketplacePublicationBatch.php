<?php
declare(strict_types=1);
namespace Omnigo;

/** Validates selected drafts before handing each approved listing to the durable publication queue. */
final class MarketplacePublicationBatch
{
    public function __construct(private Database $db,private MarketplacePublicationQueue $queue,private InventoryProductContent $content) {}

    public function run(int $company,array $card,int $actor,array $input,bool $submit):array
    {
        $key=$card['product_key'];
        if(!InventoryWorkflow::enabled($this->db,$company))
            throw new \OutOfBoundsException('Toplu ilan gönderimi bu mağazada etkin değil.');
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $requests=$input['channels']??null;
        $version=$input['version']??null;
        if(!is_array($requests)||!array_is_list($requests)||!$requests||count($requests)>11||!is_int($version)||
            ($submit&&($input['confirmed']??null)!==true))
            throw new \InvalidArgumentException('Pazaryerlerini ve gönderim onayını kontrol edin.');
        $content=$this->content->configuration($company,$key);
        if($content['version']!==$version)throw new \DomainException('İlan taslakları değişti. Ürün kartını yenileyin.');
        $channels=array_column($content['channels'],null,'id');
        $drafts=array_column($content['listingDrafts'],null,'provider');
        $selected=[];
        foreach($requests as $request){
            $provider=is_array($request)?($request['provider']??null):null;
            if(!is_string($provider)||isset($selected[$provider])||!isset($channels[$provider])||
                !in_array($provider,[...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS],true))
                throw new \InvalidArgumentException('Bu mağazanın pazaryerlerini birer kez seçin.');
            $selected[$provider]=true;
        }
        $rows=[];
        $deadline=time()+24;
        foreach(array_keys($selected) as $provider){
            $draft=$drafts[$provider]??null;
            $row=['provider'=>$provider,'title'=>$draft['title']??'','categoryId'=>$draft['categoryId']??'',
                'quantity'=>$draft['quantity']??null,'priceCents'=>$draft['priceCents']??null];
            if($draft!==null){
                $catalogImages=MarketplacePublicationRequirements::usesCatalog($provider,$draft);
                $row['imageCount']=$catalogImages?0:(in_array($provider,DirectListingPublication::PROVIDERS,true)
                    ?count(DirectListingPublication::draftImages($draft['publicationDraft']??[]))
                    :count($draft['submissionFields']['images']??[]));
                if($catalogImages)$row['usesCatalogImages']=true;
                if($provider==='ciceksepeti')$row['imageCount']=min($row['imageCount'],DirectListingPublication::CICEK_IMAGE_LIMIT);
            }
            try{
                if($draft!==null)InventoryPublicationProfile::requireChannel($content['publicationProduct']['profile']??null,$provider,$draft);
                $rows[]=[...$row,...$this->process($company,$card,$actor,$version,$provider,$draft,$content['variants']!==[],$submit,$deadline)];
            }catch(\DomainException|\InvalidArgumentException|\OutOfBoundsException|HttpError $error){
                $rows[]=[...$row,'state'=>'blocked','message'=>$error->getMessage()];
            }catch(MarketplaceStockFailure $error){
                $rows[]=[...$row,'state'=>'blocked','message'=>'Pazaryeri doğrulaması tamamlanamadı'.($error->httpStatus?' (HTTP '.$error->httpStatus.')':'').'.'];
            }
        }
        return ['rows'=>$rows,'version'=>$version,'sku'=>$card['sku'],'barcode'=>$card['barcode']];
    }

    public function status(int $company,array $card):array
    {
        $key=$card['product_key'];
        if(!InventoryWorkflow::enabled($this->db,$company))
            throw new \OutOfBoundsException('Toplu ilan gönderimi bu mağazada etkin değil.');
        (new InventoryVisibility($this->db))->requireVisible($company,$key);
        $rows=[];
        foreach((new InventoryChannelTemplates($this->db))->channels($company) as $channel){
            $job=$this->queue->status($company,$key,$channel['id']);
            if($job)$rows[]=$job;
        }
        return ['rows'=>$rows];
    }

    private function process(int $company,array $card,int $actor,int $version,string $provider,?array $draft,
        bool $hasVariants,bool $submit,int $deadline):array
    {
        if(!$this->queue->ready())throw new \DomainException('İlan kuyruğu hazır değil.');
        if($hasVariants)throw new \DomainException('Bu gönderim tek barkodlu ürünleri destekliyor.');
        $job=$this->queue->status($company,$card['product_key'],$provider);
        $retry=in_array($provider,['n11','pttavm'],true)&&($job['state']??null)==='rejected'||$provider==='koctas'&&($job['state']??null)==='catalog_required'||
            $provider==='hepsiburada'&&($job['state']??null)==='shipping_rejected';
        if($job&&!$retry)return ['state'=>$job['state'],'receipt'=>$job['receipt'],...array_intersect_key($job,array_flip(['catalogSku','shippingReceipt']))];
        $label=CustomerMarketplaces::PROVIDERS[$provider]??DirectMarketplaceTransfers::LABELS[$provider]??null;
        $sellerRows=InventorySourceStock::excludeCatalogOnlySql($this->db);
        if((!$retry||$provider==='pttavm')&&$label&&$this->db->one("SELECT l.listing_key FROM inventory_listings l
            WHERE l.company_id=? AND l.product_key=? AND l.provider=? AND l.remote_id NOT LIKE 'order-sku:%' AND $sellerRows LIMIT 1",[$company,$card['product_key'],$label]))
            return ['state'=>'existing','message'=>'İlan zaten bu stok kartına bağlı. Fiyat ve stok için kartın Fiyat / Stok ekranını kullanın.'];
        if($draft===null)return ['state'=>'blocked','message'=>'Pazaryerinin ilan taslağını kaydedin.','missingFields'=>['İlan taslağı']];
        $rules=[];
        if(!$submit&&in_array($provider,['n11','trendyol','pazarama'],true)&&!MarketplacePublicationRequirements::usesCatalog($provider,$draft)&&
            trim((string)($draft['categoryId']??''))!==''){
            if(time()+3>=$deadline)throw new \DomainException('Kategori kontrolü için bu pazaryerini ayrı yeniden deneyin.');
            $rules=$this->queue->categoryFields($company,$provider,$draft['categoryId'],$deadline);
        }
        $missing=MarketplacePublicationRequirements::missing($provider,$card,$draft,$rules);
        if($missing&&$provider!=='ciceksepeti')return self::incomplete($missing);
        $args=[...($draft['submissionFields']??[]),'provider'=>$provider,'confirmed'=>true,'version'=>$version];
        if(in_array($provider,DirectListingPublication::PROVIDERS,true)){
            if(time()+2>=$deadline)throw new \DomainException('Bu pazaryerinin doğrulamasını ayrı yeniden deneyin.');
            [$configuration,$connectionVersion]=DirectListingRoutes::connection($this->db,$company,$provider);
            if(!DirectListingRoutes::approved($this->db,$company,$provider,$connectionVersion))
                throw new \DomainException('Canlı ilan gönderim yetkisi doğrulanmayı bekliyor.');
            $gateway=new DirectListingPublication($provider,$configuration,$deadline);
            if($provider==='ciceksepeti'){
                // The gateway reuses the same seller-scoped category schema during preparation.
                if(ctype_digit($draft['categoryId']??'')){
                    $missing=MarketplacePublicationRequirements::missing($provider,$card,$draft,$gateway->fields($draft['categoryId']));
                }
                if($missing)return self::incomplete($missing);
                $issues=MarketplacePublicationRequirements::imageIssues($draft,$deadline);
                if($issues)return ['state'=>'blocked','message'=>implode('. ',$issues).'.'];
            }
            if($submit)return $this->queue->enqueueDirect($company,$card,$actor,$provider,$draft,$args,$deadline);
            $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$draft['publicationDraft']??[]);
            $prepared=$gateway->prepare($card,$draft,$fields);
            $result=$gateway->preview($prepared);
            if(!in_array($result['status'],['prepared','valid'],true)){
                $issues=array_values(array_filter(array_column($result['issues']??[],'message'),'is_string'));
                return ['state'=>'blocked','issues'=>$result['issues']??[],
                    'message'=>$issues?implode(' ',array_slice($issues,0,4)):'Pazaryeri ilan bilgilerini doğrulayamadı.'];
            }
            return ['state'=>'ready','imageCount'=>$prepared['imageCount']];
        }
        if($message=$this->queue->connectionStatus($company,$provider))throw new \DomainException($message);
        if($submit)return $this->queue->enqueue($company,$card['product_key'],$actor,$args);
        $fields=MarketplacePublicationImages::fields($this->db,$company,$card,$provider,$args);
        MarketplacePublicationQueue::listingPayload($provider,$card,$draft,$fields);
        return ['state'=>'ready','imageCount'=>MarketplacePublicationRequirements::usesCatalog($provider,$draft)
            ?0:count($args['images']??[])];
    }

    private static function incomplete(array $missing):array
    {
        return ['state'=>'blocked','missingFields'=>$missing,'message'=>'Eksik zorunlu alanlar: '.implode(', ',$missing).'.'];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Normalized, read-only catalog intake. Provider adapters must supply real source identifiers. */
final class InventoryCatalog
{
    public const PROVIDERS=['Hepsiburada','n11','idefix','Pazarama','PTT AVM','Koçtaş','Trendyol'];
    public function __construct(private Database $db){}
    public static function validGtin(string $value): bool
    {
        if(!preg_match('/^(?:[0-9]{8}|[0-9]{12,14})$/D',$value))return false;
        if(trim($value,'0')==='')return false;
        $sum=0;$factor=3;
        for($i=strlen($value)-2;$i>=0;$i--){$sum+=(int)$value[$i]*$factor;$factor=$factor===3?1:3;}
        return (10-$sum%10)%10===(int)substr($value,-1);
    }
    public function ingest(int $company,string $provider,array $listing): string
    {
        // A local order reference carries no stock observation and is never a catalogue import.
        if(FiestaParasutCards::protectedStock($this->db,$company)&&(($listing['quantity']??null)!==null
            ||($listing['id']??null)!=='order-sku:'.InventoryLiveSkuIdentity::skuKey((string)($listing['sku']??''))))
            throw new \DomainException('Fiesta ürünleri ve stokları Paraşüt Ana Depo üzerinden okunuyor.');
        return $this->writeListing($company,$provider,$listing,false);
    }
    /** Isolate product identity conflicts within the page transaction. */
    public function observe(int $company,string $provider,array $listing): void
    {
        if (!$this->db->pdo->inTransaction()) {
            $this->db->transaction(fn()=>$this->observe($company,$provider,$listing));
            return;
        }
        $tenant=$this->db->one('SELECT id,name FROM companies WHERE id=?'.$this->db->lock(),[$company]);
        if(FiestaParasutCards::protectedStock($this->db,$company))return;
        $args=[$company,$provider,hash('sha256',$listing['id'])];
        $query='SELECT * FROM inventory_listings WHERE company_id=? AND provider=? AND listing_key=?';
        $old=$this->db->one($query,$args);
        $reason=null;
        $this->db->run('SAVEPOINT catalog_observation');
        try {
            $previous=MarketplaceCatalogChanges::previous($old);
            $before=(string)($previous['barcode']??'');
            $after=(string)($listing['barcode']??'');
            if($provider==='PTT AVM'&&self::validGtin($before)&&InventoryBarcodeIdentity::code($before)===InventoryBarcodeIdentity::code($after))
                $after=$listing['barcode']=$before;
            $changed=$old && InventoryLiveSkuIdentity::normalize($old['sku'])!==InventoryLiveSkuIdentity::normalize($listing['sku']);
            $idefixTarget=$changed&&$provider==='idefix'?$this->legacyIdefixTarget($company,$old,$listing,$previous):null;
            $correctLegacyIdefixSku=$changed && $provider==='idefix' && $before===$after
                && $idefixTarget===null && $this->canCorrectIdefixSku($company,$old,$listing,$previous);
            if ($changed && !$correctLegacyIdefixSku && $provider==='idefix'
                 && $idefixTarget===null && $this->retainIdefixStock($company,$old,$listing,$previous,self::fiesta($company,$tenant))) {
                $reason='İlan ve adedi doğrulandı. Yeni satıcı kodunun stok kartı eşleştirmesi incelenmeli.';
            } else {
                if ($changed && $old['sku']!=='' && !$correctLegacyIdefixSku && $idefixTarget===null
                    && (($provider==='idefix'&&$old['sku']===$listing['id'])||!self::validGtin($after)||$before!==$after))
                    throw new CatalogIdentityConflict('Satıcı kodu değişti. Aynı ürün olduğu barkodla doğrulanamadı.');
                if (self::validGtin($before) && self::validGtin($after) && $before!==$after)
                    throw new CatalogIdentityConflict('İlan barkodu değişti. Kart eşleştirmesini kontrol edin.');
                $this->writeListing($company,$provider,$listing,false,correctLegacyIdefixSku:$correctLegacyIdefixSku,
                    legacyIdefixTarget:$idefixTarget,
                    pazaramaCategoryNotice:$provider==='Pazarama'
                        ?MarketplaceCatalogChanges::pazaramaCategoryNotice($previous,$listing['sourceContent']??[]):null);
            }
        } catch (CatalogIdentityConflict $error) {
            $this->db->run('ROLLBACK TO SAVEPOINT catalog_observation');
            $reason=$error->getMessage();
        }
        $this->db->run('RELEASE SAVEPOINT catalog_observation');
        if ($reason===null) {
            $listing=['id'=>$listing['id'],...MarketplaceCatalogChanges::previous($this->db->one($query,$args)),
                'saleRestriction'=>$listing['saleRestriction']??null];
        }
        (new MarketplaceCatalogChanges($this->db))->record($company,$provider,$listing,$old,$reason);
    }

    private static function fiesta(int $company,?array $tenant):bool
    {
        return $company===4&&($tenant['name']??null)==='FIESTA ANKASTRE';
    }

    private function retainIdefixStock(int $company,array $old,array $listing,array $previous,bool $fiesta):bool
    {
        $id=$listing['id'];
        $quantity=$listing['quantity']??null;
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{6,63}$/D',$id) || $old['sku']!==$id
            || ($listing['barcode']??'')!==$id || $previous['barcode']!==$id
            || empty($previous['identityVerified']) || empty($listing['sku'])
            || empty($listing['model']) || $listing['model']!==($previous['model']??null)
            || $listing['title']!==($previous['sourceTitle']??null)
            || !is_int($quantity) || $quantity<0 || $quantity>100000000) return false;
        $card=$this->db->one('SELECT sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',
            [$company,$old['product_key']]);
        if (!$card || $card['sku']!==$id || !in_array($card['barcode'],['',$id],true)) return false;

        // The same offer can confirm quantity while the new seller code is unresolved.
        $evidence=json_decode($old['evidence'],true,32,JSON_THROW_ON_ERROR);
        $evidence['observedSellerSku']=$listing['sku'];
        $evidence['saleActive']=is_bool($listing['saleActive']??null)?(int)$listing['saleActive']:null;
        unset($evidence['panelObservation'],$evidence['idefixSellerOffer']);
        if($fiesta)unset($evidence['listingFields']);
        $now=gmdate('Y-m-d\TH:i:s\Z');
        // Keep the confirmed seller offer separate from the unresolved stock-card price and SKU.
        if(($listing['saleActive']??null)===true){
            $evidence['idefixSellerOffer']=['id'=>$id,'sku'=>$listing['sku'],'quantity'=>$quantity,
                'priceCents'=>$listing['offerPriceCents']??null,'observedAt'=>$now];
        }
        $this->db->run("UPDATE inventory_listings SET source_quantity=?,observed_at=?,evidence=?
            WHERE company_id=? AND provider='idefix' AND listing_key=?",
            [$quantity,$now,json_encode($evidence,JSON_THROW_ON_ERROR),$company,$old['listing_key']]);
        return true;
    }

    private function canCorrectIdefixSku(int $company,array $old,array $listing,array $previous):bool
    {
        $sku=InventoryLiveSkuIdentity::normalize($listing['sku']);
        // Legacy imports used the pool identifier as the seller SKU. Correct it
        // only on the card that already carries the newly observed seller code.
        if ($old['sku']!==$listing['id'] || ($listing['barcode']??'')!==$listing['id']
            || empty($previous['identityVerified']) || $sku===''
            || $sku!==InventoryLiveSkuIdentity::normalize($listing['model']??'')
            || $sku!==InventoryLiveSkuIdentity::normalize($previous['model']??'')
            || ($previous['sourceTitle']??'')!==$listing['title']) return false;
        $card=$this->db->one('SELECT sku FROM inventory_products WHERE company_id=? AND product_key=?',
            [$company,$old['product_key']]);
        return $card && $sku===InventoryLiveSkuIdentity::normalize($card['sku']);
    }

    private function legacyIdefixTarget(int $company,array $old,array $listing,array $previous):?string
    {
        $gtin=InventoryProductMatch::barcode($listing['id']);
        $sku=$listing['sku'];
        if($gtin===''||$sku===''||($listing['confirmedIdefixSellerSku']??null)!==$sku
            ||$old['remote_id']!==$listing['id']||$old['sku']!==$listing['id']
            ||($listing['barcode']??null)!==$listing['id']||($previous['barcode']??null)!==$listing['id']
            ||empty($previous['identityVerified'])||!empty($previous['catalogRemoved'])||!empty($previous['deleted'])
            ||isset($previous['verifiedOfferCard'])||($previous['observedSellerSku']??$sku)!==$sku
            ||($previous['sourceTitle']??null)!==$listing['title']
            ||($previous['model']??'')!==($listing['model']??''))return null;

        $origin=$old['product_key'];
        $legacy=$this->db->one('SELECT sku,barcode FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$origin]);
        if(!$legacy||$legacy['sku']!==$listing['id']
            ||($legacy['barcode']!==''&&InventoryProductMatch::barcode($legacy['barcode'])!==$gtin))return null;
        $barcodes=[];
        foreach([8,12,13,14] as $length){
            $value=substr($gtin,-$length);
            if(InventoryProductMatch::barcode($value)===$gtin)$barcodes[]=$value;
        }
        $slots=implode(',',array_fill(0,count($barcodes),'?'));
        $primary=InventoryStockCard::primaryProductSql($this->db);
        $cards=$this->db->all("SELECT p.product_key,p.sku,p.barcode FROM inventory_products p
            WHERE p.company_id=? AND p.product_key<>? AND $primary
            AND (UPPER(TRIM(p.sku))=? OR TRIM(p.barcode) IN ($slots))",
            [$company,$origin,InventoryLiveSkuIdentity::normalize($sku),...$barcodes]);
        if(count($cards)!==1||$cards[0]['sku']!==$sku||InventoryProductMatch::barcode($cards[0]['barcode'])!==$gtin)return null;
        $target=$cards[0]['product_key'];
        if($this->db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=? AND product_key IN (?,?)',[$company,$origin,$target])
            ||$this->db->one("SELECT 1 FROM inventory_links WHERE company_id=? AND (product_key IN (?,?) OR source_product IN (?,?))",
                [$company,$origin,$target,$origin,$target]))return null;
        $canonical=InventoryStockCard::productKeySql($this->db,'l');
        $observedSku="JSON_EXTRACT(CASE WHEN JSON_VALID(l.evidence) THEN l.evidence END,'$.observedSellerSku')";
        if($this->db->mysql())$observedSku="JSON_UNQUOTE($observedSku)";
        $competing=$this->db->all("SELECT l.evidence FROM inventory_listings l
            WHERE l.company_id=? AND l.provider='idefix' AND l.listing_key<>? AND l.remote_id NOT LIKE 'order-sku:%' AND l.observed_at>=?
            AND ($canonical=? OR l.remote_id=? OR UPPER(TRIM(l.sku))=? OR UPPER(TRIM($observedSku))=?)",
            [$company,$old['listing_key'],gmdate('Y-m-d\TH:i:s\Z',time()-1800),$target,$listing['id'],
                InventoryLiveSkuIdentity::normalize($sku),InventoryLiveSkuIdentity::normalize($sku)]);
        foreach($competing as $row){
            $proof=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            if(empty($proof['catalogRemoved'])&&empty($proof['deleted']))return null;
        }
        if($this->cardRepairPending($company,$origin,$target))return null;
        return $target;
    }

    /** Accept a removed seller suffix only when the same open offer now identifies one existing card. */
    private function pttCodeCorrection(int $company,array $old,array $listing,array $evidence,string $target):bool
    {
        $sku=$listing['sku'];
        $ean=$listing['barcode']??'';
        $origin=$old['product_key'];
        if($origin===$target||$old['remote_id']!==$listing['id']||!ctype_digit($listing['id'])
            ||!preg_match('/^'.preg_quote($sku,'/').'-[0-9]{1,6}$/iD',$old['sku'])
            ||($old['sku']!==($evidence['stockBarcode']??null))||$sku!==($listing['stockBarcode']??null)
            ||($evidence['identityVerified']??false)!==true||($evidence['saleActive']??null)!==1
            ||($listing['saleActive']??null)!==true||($listing['quantity']??0)<=0
            ||($evidence['sourceTitle']??null)!==$listing['title']
            ||!self::validGtin($ean)||($evidence['barcode']??null)!==$ean||($evidence['sourceBarcode']??null)!==$ean
            ||array_intersect_key($evidence,array_flip(['pttSellerCard','verifiedOfferCard','retainedCard','retainedBarcode',
                'observedSellerSku','alignedCatalogueBarcode','openingPending','openingCheckUntil']))
            ||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved']))return false;
        foreach([$listing,$evidence] as $item){
            if(($item['stockHasVariants']??null)!==false||!empty($item['pttIdentifierConflict'])
                ||($item['pttEan']??null)!==$ean||(!empty($item['pttGtin'])&&$item['pttGtin']!==$ean))return false;
        }
        $cards=$this->db->all('SELECT product_key,sku,barcode FROM inventory_products WHERE company_id=?
            AND (product_key=? OR UPPER(TRIM(sku))=? OR barcode=?)',
            [$company,$origin,InventoryLiveSkuIdentity::normalize($sku),$ean]);
        if(count($cards)!==2)return false;
        $byKey=array_column($cards,null,'product_key');
        foreach([$origin=>$old['sku'],$target=>$sku] as $key=>$code){
            if(($byKey[$key]['sku']??null)!==$code||$byKey[$key]['barcode']!==$ean
                ||InventoryStockCard::primaryKey($this->db,$company,$key)!==$key)return false;
        }
        $canonical=InventoryStockCard::productKeySql($this->db,'l');
        if($this->db->one("SELECT 1 FROM inventory_listings l WHERE l.company_id=? AND l.provider='PTT AVM'
            AND l.listing_key<>? AND ($canonical=? OR UPPER(TRIM(l.sku))=? OR l.remote_id=?)",
            [$company,$old['listing_key'],$target,InventoryLiveSkuIdentity::normalize($sku),$listing['id']])
            ||$this->db->one('SELECT 1 FROM inventory_removed_products WHERE company_id=? AND product_key IN (?,?)',[$company,$origin,$target])
            ||$this->db->one('SELECT 1 FROM inventory_links WHERE company_id=? AND (product_key IN (?,?) OR source_product IN (?,?))',
                [$company,$origin,$target,$origin,$target]))return false;
        return !$this->cardRepairPending($company,$origin,$target);
    }

    private function cardRepairPending(int $company,string $origin,string $target):bool
    {
        foreach(['marketplace_stock_requests'=>['product_key',"state NOT IN ('succeeded','failed')"],
            MarketplaceListingTransfers::TABLE=>['card_key','done=0']] as $table=>[$column,$condition]){
            if(IntegrationImportSchema::tableAvailable($this->db,$table,$column)&&$this->db->one(
                "SELECT 1 FROM $table WHERE company_id=? AND $column IN (?,?) AND $condition",[$company,$origin,$target]))return true;
        }
        $common=new InventoryCommonStock($this->db);
        if(!$common->enabled($company))return false;
        foreach([$origin,$target] as $product){
            $pending=$common->pending($company,$product);
            if($pending&&(int)$pending['observed_after']>=$common->oldestMovement()&&(int)$pending['next_run']!==PHP_INT_MAX
                &&!$common->completed($company,$pending))return true;
        }
        return false;
    }

    /** Return null for previously seen source rows or hidden canonical products. */
    public function ingestNew(int $company,string $provider,array $listing): ?string
    {
        return $this->protectedIntake($company,$provider,$listing,true);
    }
    public function ingestReplay(int $company,string $provider,array $listing): ?string
    {
        return $this->protectedIntake($company,$provider,$listing,false);
    }
    private function protectedIntake(int $company,string $provider,array $listing,bool $onlyNew): ?string
    {
        if(!$this->db->pdo->inTransaction())return $this->db->transaction(fn()=>$this->protectedIntake($company,$provider,$listing,$onlyNew));
        if(FiestaParasutCards::protectedStock($this->db,$company))return null;
        $this->db->run('SAVEPOINT inventory_new_listing');
        try{
            $key=$this->writeListing($company,$provider,$listing,$onlyNew,true);
        }catch(CatalogIdentityConflict $error){
            if($provider!=='PTT AVM')throw $error;
            $this->db->run('ROLLBACK TO SAVEPOINT inventory_new_listing');
            $this->db->run('RELEASE SAVEPOINT inventory_new_listing');
            $old=$this->db->one('SELECT * FROM inventory_listings WHERE company_id=? AND provider=? AND listing_key=?',
                [$company,$provider,hash('sha256',$listing['id'])]);
            (new MarketplaceCatalogChanges($this->db))->record($company,$provider,$listing,$old,$error->getMessage());
            return null;
        }
        if($key===null)$this->db->run('ROLLBACK TO SAVEPOINT inventory_new_listing');
        $this->db->run('RELEASE SAVEPOINT inventory_new_listing');
        return $key;
    }
    private function writeListing(int $company,string $provider,array $listing,bool $onlyNew,bool $preserveProduct=false,
        bool $correctLegacyIdefixSku=false,?string $legacyIdefixTarget=null,?array $pazaramaCategoryNotice=null): ?string
    {
        if($provider==='Shopify')throw new \InvalidArgumentException('Shopify ürünleri ortak stok kataloğuna eklenemez.');
        if(!in_array($provider,[...self::PROVIDERS,...array_values(DirectMarketplaceTransfers::LABELS)],true)||!is_string($listing['id']??null)||trim($listing['id'])===''||strlen($listing['id'])>180||trim($listing['title']??'')===''||mb_strlen($listing['title'])>500||strlen($listing['sku']??'')>180)throw new \InvalidArgumentException('Katalog kimliğini kontrol edin.');
        $quantity=$listing['quantity']??null;
        if($quantity!==null&&(!is_int($quantity)||$quantity<0||$quantity>100000000))throw new \InvalidArgumentException('Kaynak stok miktarı doğrulanamadı.');
        $source=hash('sha256',$listing['id']);$now=gmdate('Y-m-d\TH:i:s\Z');
        $write=function()use($company,$provider,$listing,$quantity,$source,$now,$onlyNew,$preserveProduct,$correctLegacyIdefixSku,$legacyIdefixTarget,$pazaramaCategoryNotice){
            // Serialize concurrent catalog imports for this tenant, without touching integration settings.
            $tenant=$this->db->one('SELECT * FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            if(!$tenant)throw new \OutOfBoundsException('Müşteri bulunamadı.');
            $old=$this->db->one('SELECT * FROM inventory_listings WHERE company_id=? AND provider=? AND listing_key=?',[$company,$provider,$source]);
            if($onlyNew&&$old)return null;
            $evidence=$old?json_decode($old['evidence'],true,32,JSON_THROW_ON_ERROR):['observations'=>[],'periods'=>[]];
            $fiesta=($tenant['name']??null)==='FIESTA ANKASTRE';
            $opening=$fiesta&&(!empty($evidence['openingPending'])||isset($evidence['openingCheckUntil']));
            if($fiesta)unset($evidence['openingCheckUntil'],$evidence['openingPending']);
            $wasClosed=in_array($evidence['saleActive']??null,[0,false],true);
            $pttUpgrade=false;
            if($provider==='PTT AVM'){
                $previous=($evidence['pttGtin']??'')?:($evidence['pttEan']??'');
                $observed=($listing['pttGtin']??'')?:($listing['pttEan']??'');
                // Some legacy offers repeated the seller stock code in the EAN field.
                // Accept a real EAN only for the same non-variant offer, never to reassign a card.
                $pttUpgrade=$old&&$previous!==''&&!self::validGtin($previous)&&self::validGtin($observed)
                    &&$old['remote_id']===$listing['id']&&$old['sku']===$previous&&($listing['sku']??null)===$previous
                    &&($evidence['sourceBarcode']??null)===$previous&&($evidence['stockBarcode']??null)===$previous
                    &&($listing['stockBarcode']??null)===$previous&&($listing['barcode']??null)===$observed
                    &&empty($evidence['stockHasVariants'])&&empty($listing['stockHasVariants'])&&!isset($evidence['pttSellerCard'])
                    &&($evidence['sourceTitle']??null)===$listing['title']&&empty($evidence['barcode']);
                if(!empty($listing['pttIdentifierConflict'])||(!$pttUpgrade&&$previous!==''&&$observed!==''
                    &&InventoryBarcodeIdentity::code($previous)!==InventoryBarcodeIdentity::code($observed)))
                    throw new CatalogIdentityConflict('PTT AVM ürününün EAN ve barkod bilgileri çelişiyor. İlan eşleştirmesini kontrol edin.');
            }
            unset($evidence['observedSellerSku'],$evidence['idefixSellerOffer']);
            $sku=trim($listing['sku']??'');
            $evidence['sellerSkuCaptured']=true;
            $sourceBarcode=InventoryBarcodeIdentity::barcode($listing['barcode']??null);
            $barcode=self::validGtin($sourceBarcode)?$sourceBarcode:'';
            $resolved=$sku!=='';
            $identity=InventoryLiveSkuIdentity::load($this->db,$company);
            $aliasBarcode=$barcode;
            if($aliasBarcode===''&&$old&&$old['sku']===$sku)$aliasBarcode=$evidence['alignedCatalogueBarcode']??$evidence['barcode']??'';
            $aligned=$resolved?$identity->alignedCatalogueKey($sku,$aliasBarcode):null;
            $bound=$resolved&&$provider==='Pazarama'?$identity->pazaramaOfferCard($listing['id'],$sku,$sourceBarcode):null;
            if($provider==='PTT AVM'&&isset($evidence['pttSellerCard'])){
                $binding=$evidence['pttSellerCard'];
                if($old['product_key']!==$binding['target']||$sku!==$binding['sku']||!empty($listing['stockHasVariants'])
                    ||($listing['stockBarcode']??null)!==$binding['stockBarcode']||($listing['pttEan']??null)!==$binding['ean']
                    ||($sourceBarcode!==''&&$sourceBarcode!==$binding['ean'])||(!empty($listing['pttGtin'])&&$listing['pttGtin']!==$binding['ean']))
                    throw new CatalogIdentityConflict('PTT AVM satıcı kodu veya ürün barkodu değişti. Kart eşleştirmesini kontrol edin.');
                $bound=$binding['target'];
            }
            if(in_array($provider,['Koçtaş','Hepsiburada','n11','idefix'],true)&&isset($evidence['verifiedOfferCard'])){
                $binding=$evidence['verifiedOfferCard'];
                if($provider==='Hepsiburada'){
                    if(empty($binding['sourceCatalogId'])||$binding['sourceCatalogId']!==($listing['sourceCatalogId']??null))
                        throw new CatalogIdentityConflict('Hepsiburada ilanının katalog kimliği değişti.');
                    if($sourceBarcode==='')$barcode=$binding['barcode'];
                    $evidence['metadataBarcode']=$binding['barcode'];
                }
                if($binding['sku']!==$sku||$binding['barcode']!==$barcode||$binding['target']!==$old['product_key'])
                    throw new CatalogIdentityConflict($provider.' ilanının doğrulanmış kart bilgileri değişti.');
                if(in_array($provider,['n11','idefix'],true)&&($binding['sourceBarcode']??'')!==$sourceBarcode)
                    throw new CatalogIdentityConflict($provider.' ilanının kaynak barkodu değişti.');
                $bound=$old['product_key'];
            }
            if($legacyIdefixTarget!==null){
                $bound=$legacyIdefixTarget;
                $evidence['verifiedOfferCard']=['target'=>$bound,'sku'=>$sku,'barcode'=>$barcode,'sourceBarcode'=>$sourceBarcode];
                unset($evidence['retainedCard'],$evidence['retainedBarcode']);
            }
            if($bound!==null)$aligned=$bound;
            if($bound===null&&$resolved&&$provider==='idefix'){
                $aligned=$identity->alignedIdefixOffer($source,$sku,(string)($listing['model']??''),$sourceBarcode)??$aligned;
            }
            if($aligned===null)unset($evidence['alignedCatalogueBarcode']);
            else $evidence['alignedCatalogueBarcode']=$aliasBarcode;
            $key=$resolved?($aligned??$identity->key($sku)):InventoryLiveSkuIdentity::pendingKey($provider,$source);
            $retainCard=($company===1&&in_array($tenant['name']??'',['Vizyona','VİZYONA','Vizyona Beyaz Eşya'],true))
                ||self::fiesta($company,$tenant);
            if($correctLegacyIdefixSku){
                if($key!==$old['product_key'])throw new CatalogIdentityConflict('İdefix satıcı kodu farklı bir karta bağlı.');
                unset($evidence['retainedCard'],$evidence['retainedBarcode']);
            }elseif($provider==='PTT AVM'&&self::fiesta($company,$tenant)&&$old&&$resolved&&$bound===null
                &&$old['sku']!==$sku&&$this->pttCodeCorrection($company,$old,$listing,$evidence,$key)){
                // Keep both product records and any closed sibling on its original card.
                $aligned=$bound=$key;
            }elseif($bound===null&&$retainCard
                &&$resolved&&!str_starts_with($listing['id'],'order-sku:')){
                $key=$identity->retainListingCard($old,$sku,$barcode,$key,$evidence);
            }
            if($pttUpgrade&&$key!==$old['product_key'])
                throw new CatalogIdentityConflict('PTT AVM ilanının yeni EAN bilgisi farklı bir karta ait.');
            $previousTitle=$evidence['sourceTitle']??null;
            $evidence['sourceTitle']=$listing['title'];
            if($provider==='Hepsiburada'){
                $sourceId=$listing['sourceCatalogId']??'';
                if($sourceId!==($evidence['sourceCatalogId']??''))unset($evidence['metadataBarcode'],$evidence['metadataTitle'],
                    $evidence['metadataContent'],$evidence['sourceContent'],$evidence['imageCandidates'],$evidence['imageTail'],$evidence['hepsiburadaPublicationFields']);
                elseif($barcode==='')$barcode=$evidence['metadataBarcode']??'';
                // Reuse only the verified title of this exact listing after a placeholder-only refresh.
                $cachedTitle=trim((string)($evidence['metadataTitle']??''));
                if(!$preserveProduct&&$resolved&&$old&&$old['product_key']===$key&&$old['sku']===$sku&&$sourceId!==''
                    &&$cachedTitle!==''&&!str_starts_with($cachedTitle,'Stok kodu:')&&$cachedTitle!==$sku
                    &&str_starts_with($listing['title'],'Stok kodu:')&&!FiestaParasutCards::protectedStock($this->db,$company)){
                    $this->db->run("UPDATE inventory_products SET title=?,version=version+1 WHERE company_id=? AND product_key=?
                        AND sku=? AND (title LIKE 'Stok kodu:%' OR title=sku)
                        AND NOT EXISTS (SELECT 1 FROM inventory_manual_products WHERE company_id=? AND product_key=?)",
                        [$cachedTitle,$company,$key,$sku,$company,$key]);
                }
                $evidence['sourceCatalogId']=$sourceId;
            }
            $evidence['skuConfirmed']=(int)$resolved;
            unset($evidence['barcodeConfirmed']);
            if($onlyNew&&(new InventoryVisibility($this->db))->removed($company,$key))return null;
            if($resolved&&$aligned===null&&(!$preserveProduct||!$this->db->one('SELECT product_key FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key])))
                $this->saveProduct($company,$key,$listing['title'],$sku,$barcode,$now,strict:false,verifiedSku:true);
            if($resolved&&$old&&$old['product_key']===$key&&$previousTitle!==null&&$previousTitle!==$listing['title']
                &&$listing['title']!==''&&!str_starts_with($listing['title'],'Stok kodu:')&&!FiestaParasutCards::protectedStock($this->db,$company)){
                $this->db->run('UPDATE inventory_products SET title=?,updated=? WHERE company_id=? AND product_key=? AND title=?
                    AND NOT EXISTS (SELECT 1 FROM inventory_manual_products WHERE company_id=? AND product_key=?)',
                    [$listing['title'],$now,$company,$key,$previousTitle,$company,$key]);
            }
            // Keep daily maximum: a later zero must not erase a positive observation on the same day.
            if($quantity!==null){
                $observations=[];$cutoff=InventoryCatalogEligibility::windowStart(new \DateTimeImmutable($now))->getTimestamp();
                foreach($evidence['observations'] as $item)if(strtotime($item['at'])>=$cutoff)$observations[substr($item['at'],0,10)]=$item;
                $day=substr($now,0,10);
                if(!isset($observations[$day])||$quantity>=$observations[$day]['quantity'])$observations[$day]=['at'=>$now,'quantity'=>$quantity];
                $evidence['observations']=array_values($observations);
            }
            $evidence['identityVerified']=$resolved;
            $evidence['invoiceCatalogId']=$listing['invoiceCatalogId']??$listing['sourceCatalogId']??'';
            if(isset($listing['invoiceModel']))$evidence['invoiceModel']=$listing['invoiceModel'];
            $evidence['model']=$listing['model']??'';
            $evidence['barcode']=$barcode;
            if($sourceBarcode==='')unset($evidence['sourceBarcode']);
            else $evidence['sourceBarcode']=$sourceBarcode;
            $display=InventoryMarketplaceIdentifiers::observation($listing,$sku,$sourceBarcode);
            if($display)$evidence['displayIdentifiers']=$display;
            else unset($evidence['displayIdentifiers']);
            $evidence['brand']=$listing['brand']??'';
            // Keep a provider's observed name and code together, never fill the pair from another listing or a draft.
            if($resolved&&isset($listing['marketplaceBrand']))$evidence['marketplaceBrand']=$listing['marketplaceBrand'];
            else unset($evidence['marketplaceBrand']);
            if(self::fiesta($company,$tenant)&&in_array($provider,['idefix','PTT AVM','Pazarama','Trendyol'],true)){
                // Listing defaults must reflect only this observation, never retained catalog content.
                unset($evidence['listingFields']);
                if($resolved&&!str_starts_with($listing['id'],'order-sku:')&&empty($listing['stockHasVariants'])
                    &&!isset($listing['idefixPoolStatus'])&&is_array($listing['listingFields']??null)){
                    $fields=InventoryCatalogPage::verifiedListingFields(array_search($provider,InventoryCatalogPage::LABELS,true),$listing['listingFields']);
                    if($fields)$evidence['listingFields']=$fields;
                }
            }
            $content=InventoryImageCandidates::captureGallery($evidence,$listing['sourceContent']??[],$listing['imageCandidates']??[]);
            if($content)$evidence['sourceContent']=array_replace($evidence['sourceContent']??[],$content);
            if($pazaramaCategoryNotice)$evidence['pazaramaCategoryNotice']=$pazaramaCategoryNotice;
            $images=$content['images']??$evidence['imageCandidates']??[];
            $evidence['imageCandidates']=array_values(array_filter(array_slice($images,0,5),[InventoryImageCandidates::class,'valid']));
            if(is_string($listing['imageBrand']??null)&&trim($listing['imageBrand'])!=='')$evidence['imageBrand']=mb_substr($listing['imageBrand'],0,180);
            $evidence['saleActive']=is_bool($listing['saleActive']??null)?(int)$listing['saleActive']:null;
            if($provider==='idefix'){
                unset($evidence['idefixPoolStatus']);
                if($quantity===null&&in_array($listing['idefixPoolStatus']??null,InventoryCatalogPage::IDEFIX_POOL_STATES,true)){
                    $evidence['idefixPoolStatus']=$listing['idefixPoolStatus'];
                    $evidence['saleActive']=0;
                }
            }
            if($provider===DirectMarketplaceTransfers::LABELS['ciceksepeti'])$evidence['saleState']=$listing['saleState']??null;
            if($provider==='Pazarama'){
                if($resolved&&$evidence['saleActive']===1)$evidence['pazaramaSaleCheckedAt']=$now;
                elseif($evidence['saleActive']===0||($old['sku']??null)!==$sku)unset($evidence['pazaramaSaleCheckedAt']);
            }
            $panel=$evidence['panelObservation']??null;
            if($panel&&!isset($panel['invalidatedAt'])&&$panel['observedAt']>time()-InventoryPanelObservation::MAX_AGE){
                $snapshot=['companyId'=>$company,'provider'=>$provider,'listingId'=>$listing['id'],'sku'=>$listing['sku']??'',
                    'barcode'=>$listing['id'],'title'=>$listing['title'],'quantity'=>$quantity];
                if(!InventoryPanelObservation::current($snapshot,$panel,time()))$evidence['panelObservation']['invalidatedAt']=time();
            }
            $evidence['offerPriceCents']=$listing['offerPriceCents']??null;
            if($provider==='PTT AVM'){
                $evidence['stockBarcode']=$listing['stockBarcode']??'';
                $evidence['stockHasVariants']=!empty($listing['stockHasVariants']);
                foreach(['pttGtin','pttEan'] as $field){
                    if(empty($listing[$field]))unset($evidence[$field]);
                    else $evidence[$field]=$listing[$field];
                }
            }
            if(in_array($provider,['Koçtaş','Amazon Türkiye'],true))$evidence['stockWriteEligible']=($listing['stockWriteEligible']??false)===true;
            if($resolved&&$bound===null)$this->saveAliases($company,$provider,$key,[$sku]);
            // Preserve a new or reopened offer until the seller feed actually confirms its status.
            $identityChanged=$old&&($old['product_key']!==$key||$old['sku']!==$sku);
            $quantityChanged=$old&&$quantity!==null&&$old['source_quantity']!==null&&(int)$old['source_quantity']!==$quantity;
            if($fiesta&&$old&&($identityChanged||$quantityChanged||(!$wasClosed&&$evidence['saleActive']===0))
                &&IntegrationImportSchema::tableAvailable($this->db,'inventory_change_events','event_key')){
                (new InventoryListingOpening($this->db))->cancel($company,$provider,$source);
            }
            $checkOpening=$fiesta&&(!$old||$wasClosed||($opening&&!$identityChanged&&!$quantityChanged))
                &&!str_starts_with($listing['id'],'order-sku:');
            $ready=$resolved&&$evidence['saleActive']===1&&$quantity!==null;
            if($checkOpening&&!$ready&&$evidence['saleActive']!==0)$evidence['openingPending']=true;
            $json=json_encode($evidence,JSON_THROW_ON_ERROR);
            if($old)$this->db->run('UPDATE inventory_listings SET product_key=?,sku=?,evidence=?,source_quantity=?,observed_at=? WHERE company_id=? AND provider=? AND listing_key=?',[$key,$sku,$json,$quantity,$now,$company,$provider,$source]);
            else $this->db->run('INSERT INTO inventory_listings(company_id,provider,listing_key,remote_id,product_key,sku,evidence,source_quantity,observed_at) VALUES(?,?,?,?,?,?,?,?,?)',[$company,$provider,$source,$listing['id'],$key,$sku,$json,$quantity,$now]);
            (new ProductStockRebase($this->db))->observe($company,$key,$provider,$listing['id'],$sku,$quantity);
            if($checkOpening&&$ready){
                (new InventoryListingOpening($this->db))->record($company,$key,$provider,$source,$sku,$quantity);
            }
            return $key;
        };
        return $this->db->pdo->inTransaction()?$write():$this->db->transaction($write);
    }

    public function saveProduct(int $company,string $key,string $title,string $sku,string $barcode,string $now,bool $strict=true,bool $verifiedSku=false):void
    {
        $product=$this->db->one('SELECT * FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]);
        if(!$product){
            $this->db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(?,?,?,?,?,?,?)',[$company,$key,$title,$sku,$barcode,'',$now]);
            if(FiestaParasutCards::protectedStock($this->db,$company)){
                // Preserve references for historical channel records without adding a second visible catalog.
                $this->db->run('INSERT INTO inventory_removed_products(company_id,product_key,removed_at,actor_id) VALUES(?,?,?,0)',[$company,$key,$now]);
                return;
            }
            InventoryProductPosition::remember($this->db,$company,$key);
            (new InventoryImageQueue($this->db))->enqueue($company,$key);
            return;
        }
        $different=$barcode!==''&&$product['barcode']!==''&&InventoryBarcodeIdentity::code($barcode)!==InventoryBarcodeIdentity::code($product['barcode']);
        if($different&&self::barcodeConflict($product,$sku,$barcode,$strict,$verifiedSku))throw new CatalogIdentityConflict('Ürün barkod eşleşmesi farklı; ürün bilgilerini kontrol edin.');
        $placeholder=str_starts_with($product['title'],'Stok kodu:');
        if((($barcode!==''&&!$different)||$placeholder)&&!FiestaParasutCards::protectedStock($this->db,$company))
            $this->db->run('UPDATE inventory_products SET title=?,barcode=? WHERE company_id=? AND product_key=?',
                [str_starts_with($title,'Stok kodu:')||($verifiedSku&&!$placeholder)?$product['title']:$title,
                    $different?$product['barcode']:($barcode?:$product['barcode']),$company,$key]);
    }

    private static function barcodeConflict(array $product,string $sku,string $barcode,bool $strict,bool $verifiedSku): bool
    {
        $sameSku=trim($sku)!==''&&mb_strtoupper(trim($product['sku']))===mb_strtoupper(trim($sku));
        return $barcode!==''&&$product['barcode']!==''&&InventoryBarcodeIdentity::code($barcode)!==InventoryBarcodeIdentity::code($product['barcode'])
            &&($strict||(!$sameSku&&!$verifiedSku));
    }

    public function saveAliases(int $company,string $provider,string $key,array $aliases):void
    {
        foreach(array_unique($aliases) as $alias){
            $alias=trim((string)$alias);
            if($alias==='')continue;
            $hash=hash('sha256',mb_strtoupper($alias));
            if(!$this->db->one('SELECT product_key FROM inventory_aliases WHERE company_id=? AND provider=? AND alias_key=? AND product_key=?',[$company,$provider,$hash,$key]))
                $this->db->run('INSERT INTO inventory_aliases(company_id,provider,alias_key,product_key) VALUES(?,?,?,?)',[$company,$provider,$hash,$key]);
        }
    }
    public function matchSku(int $company,string $provider,string $sku): ?string
    {
        if(!in_array($provider,self::PROVIDERS,true)||trim($sku)==='')return null;
        $key=InventoryLiveSkuIdentity::load($this->db,$company)->key($sku);
        $code=InventoryLiveSkuIdentity::normalize($sku);
        foreach($this->db->all('SELECT sku FROM inventory_listings WHERE company_id=? AND provider=? AND product_key=?',[$company,$provider,$key]) as $row)
            if(InventoryLiveSkuIdentity::normalize($row['sku'])===$code)return $key;
        return null;
    }
}

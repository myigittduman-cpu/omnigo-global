<?php
declare(strict_types=1);
namespace Omnigo;

/** Supplementary readbacks must never displace the quantity evidence in catalog_observed. */
final class MarketplaceCatalogChanges
{
    public function __construct(private Database $db) {}

    public static function previous(?array $row): array
    {
        if (!$row) return [];
        $e = json_decode($row['evidence'], true, 64, JSON_THROW_ON_ERROR);
        return [
            ...$e, 'title'=>$e['sourceTitle'] ?? null, 'sku'=>$row['sku'],
            'barcode'=>$e['sourceBarcode'] ?? $e['barcode'] ?? '',
            'quantity'=>$row['source_quantity'] === null ? null : (int)$row['source_quantity'],
        ];
    }

    private const PAZARAMA_CATEGORY_FIELDS=['category','categoryId'];

    private static function categoryHash(mixed $value):?string
    {
        if(!is_string($value)&&!is_int($value))return null;
        $value=trim((string)$value);
        return preg_match('/\S/u',$value)?hash('sha256',json_encode($value,JSON_THROW_ON_ERROR)):null;
    }

    /** The two Pazarama feeds can disagree. Count only values present in this row, never inherited content. */
    public static function pazaramaCategoryNotice(array $previous,array $observed):array
    {
        $notice=[];
        foreach(self::PAZARAMA_CATEGORY_FIELDS as $field){
            $state=$previous['pazaramaCategoryNotice'][$field]??[];
            $baseline=$state['confirmed']??self::categoryHash($previous['sourceContent'][$field]??null);
            $value=self::categoryHash($observed[$field]??null);
            if($baseline===null&&$value===null)continue;
            if($value===null)$notice[$field]=$state?:['confirmed'=>$baseline];
            elseif($baseline===null||$value===$baseline||$value===($state['candidate']??null))
                $notice[$field]=['confirmed'=>$value];
            else $notice[$field]=['confirmed'=>$baseline,'candidate'=>$value];
        }
        return $notice;
    }

    private static function fields(array $data,bool $usePazaramaNotice=false): array
    {
        $fields = ['title','sku','barcode','quantity','offerPriceCents','saleActive','saleState','brand','model',
            'imageCandidates','imageBrand','invoiceCatalogId','invoiceModel','sourceCatalogId','stockBarcode',
            'stockHasVariants','stockWriteEligible','sourceContent','pttGtin','pttEan'];
        $values = array_intersect_key($data, array_flip($fields));
        // Pazarama's general page omits this flag. The confirmed pass sets the
        // marker and the writer clears it on closure or a change of seller SKU.
        if (!isset($values['saleActive']) && !empty($data['pazaramaSaleCheckedAt']) && !empty($data['identityVerified']))
            $values['saleActive'] = true;
        foreach (['saleActive','stockHasVariants','stockWriteEligible'] as $key)
            if (isset($values[$key])) $values[$key] = (bool)$values[$key];
        if (isset($values['sourceContent']['images']) && is_array($values['sourceContent']['images'])) {
            $values['imageCandidates']??=$values['sourceContent']['images'];
            unset($values['sourceContent']['images']);
        } elseif (($values['imageCandidates']??null)===[]) {
            // An adapter's empty fallback does not confirm an empty gallery.
            unset($values['imageCandidates']);
        }
        if (isset($values['imageCandidates'])) {
            $values['imageCandidates'] = array_values(array_unique([
                ...array_map(InventoryImageCandidates::identity(...),$values['imageCandidates']),
                ...($data['imageTail']??[]),
            ]));
        }
        foreach ($values['sourceContent'] ?? [] as $field=>$value){
            if($usePazaramaNotice&&in_array($field,self::PAZARAMA_CATEGORY_FIELDS,true)){
                $digest=$data['pazaramaCategoryNotice'][$field]['confirmed']??self::categoryHash($value);
                if($digest!==null)$values['content.'.$field]=$digest;
            }else $values['content.'.$field]=hash('sha256',json_encode($value,JSON_THROW_ON_ERROR));
        }
        unset($values['sourceContent']);
        return $values;
    }

    private static function sameGallery(array $before,array $after,bool $legacy):bool
    {
        // Older rows stored at most five images. Establish the missing tail once, without an enrichment alert.
        if($legacy&&count($before)===5&&count($after)>5&&!array_diff($before,$after))return true;
        if(count($before)!==count($after))return false;
        sort($before,SORT_STRING);
        sort($after,SORT_STRING);
        return $before===$after;
    }

    private static function diff(array $previous,array $next,bool $legacyGallery): array
    {
        $changes = [];
        foreach ($next as $field=>$value) {
            $before = $previous[$field] ?? null;
            if($before===$value)continue;
            if($field==='imageCandidates'&&is_array($before)&&is_array($value)&&self::sameGallery($before,$value,$legacyGallery))continue;
            if (!(($before === null || $before === '') && ($value === null || $value === '' || $value === [])))
                $changes[$field] = ['before'=>$before,'after'=>$value];
        }
        return $changes;
    }

    public function record(int $company,string $provider,array $item,?array $old,?string $reason): void
    {
        $usePazaramaNotice=$provider==='Pazarama'&&$reason===null;
        // Identity conflicts use the unpersisted adapter row, whose candidates are only the preview.
        if($reason!==null&&isset($item['sourceContent']['images'])){
            $item['imageCandidates']=$item['sourceContent']['images'];
            unset($item['imageTail']);
        }
        $previous=self::previous($old);
        $changes = self::diff(self::fields($previous,$usePazaramaNotice),self::fields($item,$usePazaramaNotice),!isset($previous['imageTail']));
        // The first seller-status observation establishes a baseline, not a change made at the marketplace.
        if($provider==='idefix'&&$old&&$reason===null&&!isset($previous['saleActive'])
            &&$old['sku']===$item['sku']&&isset($item['saleActive'])){
            unset($changes['saleActive']);
            // Dropping unverified pool values is a correction to our source, not a seller edit.
            if(isset($item['idefixPoolStatus'])&&$item['quantity']===null&&$item['offerPriceCents']===null)
                unset($changes['quantity'],$changes['offerPriceCents']);
        }
        $key = hash('sha256',"catalog-review\0".$provider."\0".$item['id']);
        $pending = $this->db->one("SELECT payload FROM inventory_change_events WHERE company_id=? AND event_key=? AND state='catalog_review'",[$company,$key]);
        if (!$reason && !$changes && !$pending) return;
        $entry = ['provider'=>$provider,'listing'=>$item['id'],'sku'=>$item['sku'],'title'=>$item['title'],
            'status'=>$reason ? 'review' : ($pending ? 'resolved' : ($old ? 'changed' : 'added')),
            'reason'=>$reason,'changes'=>$changes];
        if(isset($changes['saleActive'])||isset($changes['saleState'])){
            $restriction=match($provider){
                'idefix'=>match($item['idefixPoolStatus']??null){
                    'platform_declined'=>'rejected','vendor_declined'=>'vendor_rejected',default=>null,
                },
                'Hepsiburada',DirectMarketplaceTransfers::LABELS['ciceksepeti']=>$item['saleRestriction']??null,
                default=>null,
            };
            if($restriction!==null)$entry['saleRestriction']=$restriction;
        }
        $payload = json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($pending && json_decode($pending['payload'],true,64,JSON_THROW_ON_ERROR) == $entry) return;
        $now = gmdate('c');
        if ($pending) $this->db->run('DELETE FROM inventory_change_events WHERE company_id=? AND event_key=?',[$company,$key]);
        if ($reason) {
            $product = $old['product_key'] ?? InventoryLiveSkuIdentity::pendingKey($provider,hash('sha256',$item['id']));
            $this->db->run("INSERT INTO inventory_change_events(company_id,event_key,product_key,actor_id,payload,state,created) VALUES(?,?,?,0,?,'catalog_review',?)",[$company,$key,$product,$payload,$now]);
        }
        $this->db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',[$company,'catalog_observed:'.$provider,$payload,$now]);
        (new MarketplaceChangeNotice($this->db))->publish($company,$this->db->insertId(),$entry,$old['listing_key']??null,$old['observed_at']??null);
    }

    private function readback(int $company,string $provider,array $row,array $evidence,array $changes,string $status='changed',bool $operatorSent=false,?string $operatorName=null): void
    {
        $listing=$row['remote_id'];
        if(!$changes||$listing===''||str_starts_with($listing,'order-sku:')
            ||!empty($evidence['deleted'])||!empty($evidence['catalogRemoved']))return;
        $entry=['provider'=>$provider,'listing'=>$listing,'sku'=>$row['sku'],
            'title'=>$evidence['metadataTitle']??$evidence['sourceTitle']??$row['sku'],
            'status'=>$status,'reason'=>null,'changes'=>$changes];
        if($operatorSent)$entry['operatorSent']=true;
        $this->db->run('INSERT INTO audit(company_id,action,after_value,created) VALUES(?,?,?,?)',
            [$company,'catalog_readback:'.$provider,json_encode($entry,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),gmdate('c')]);
        (new MarketplaceChangeNotice($this->db))->publish($company,$this->db->insertId(),$entry,$row['listing_key']??null,operatorName:$operatorSent?$operatorName:null);
    }

    public function metadata(int $company,array $row,array $before,array $after): void
    {
        if(empty($after['identityVerified']))return;
        $fields=static fn(array $data):array=>self::fields([
            'title'=>$data['metadataTitle']??$data['sourceTitle']??'',
            'barcode'=>$data['metadataBarcode']??$data['sourceBarcode']??$data['barcode']??'',
            'imageBrand'=>$data['imageBrand']??'','imageCandidates'=>$data['imageCandidates']??null,'imageTail'=>$data['imageTail']??[],
            'sourceContent'=>array_replace($data['sourceContent']??[],$data['metadataContent']??[]),
        ]);
        try{
            $this->readback($company,'Hepsiburada',$row,$after,self::diff($fields($before),$fields($after),!isset($before['imageTail'])));
        }catch(\Throwable){
            error_log('Could not record marketplace metadata changes.');
        }
    }

    public function sale(int $company,array $row,array $evidence,bool $active,bool $operatorSent=false,?string $operatorName=null): void
    {
        $before=isset($evidence['saleActive'])?(bool)$evidence['saleActive']:null;
        if($before===$active)return;
        try{
            $this->readback($company,$row['provider'],$row,$evidence,['saleActive'=>['before'=>$before,'after'=>$active]],operatorSent:$operatorSent,operatorName:$operatorName);
        }catch(\Throwable){
            error_log('Could not record verified sale state.');
        }
    }

    /** Only compare completed passes for the same connection. Never mutate listing evidence or quantities. */
    public function completedPass(int $company,string $provider,int $start,bool $verifiedEmpty=false): void
    {
        if(!isset(InventoryCatalogPage::LABELS[$provider]))return;
        try{
            $previous=$this->db->one('SELECT p.started_at,p.completed_at,c.updated FROM inventory_catalog_verified_passes p
                JOIN records c ON c.company_id=p.company_id AND c.kind=?
                WHERE p.company_id=? AND p.provider=? ORDER BY c.updated DESC LIMIT 1',
                ['integration_'.$provider,$company,$provider]);
            $connected=strtotime($previous['updated']??'');
            if(!$connected||$connected>=(int)$previous['started_at'])return;
            $this->removed($company,InventoryCatalogPage::LABELS[$provider],(int)$previous['started_at'],
                (int)$previous['completed_at'],$start,$verifiedEmpty,[]);
        }catch(\Throwable){
            error_log('Could not record catalogue removals.');
        }
    }

    public function directPass(int $company,string $provider,?array $before,array $state): void
    {
        if(!$before||empty($state['catalogFullCoverage'])||isset($state['page']))return;
        try{
            $old=json_decode($before['preference_value'],true,64,JSON_THROW_ON_ERROR);
            if(empty($old['catalogFullCoverage'])||!isset($old['connectionVersion'])
                ||$old['connectionVersion']!==$state['connectionVersion'])return;
            $this->removed($company,$provider,(int)($old['catalogPassStartedAt']??0),
                (int)strtotime($old['lastCompletedAt']??''),(int)$state['catalogPassStartedAt'],true,
                array_column($state['catalogPending']??[],'sku'));
        }catch(\Throwable){
            error_log('Could not record direct marketplace removals.');
        }
    }

    private function removed(int $company,string $provider,int $previous,int $end,int $start,bool $allowEmpty,array $pending): void
    {
        if($previous<1||$end<$previous||$start<=$end||$start>time())return;
        if(!$allowEmpty&&!$this->db->one("SELECT 1 FROM inventory_listings WHERE company_id=? AND provider=?
            AND remote_id<>'' AND remote_id NOT LIKE 'order-sku:%' AND observed_at>=? LIMIT 1",
            [$company,$provider,gmdate('Y-m-d\TH:i:s',$start)]))return;
        $excluded=array_fill_keys(array_map([InventoryLiveSkuIdentity::class,'normalize'],$pending),true);
        $rows=$this->db->run("SELECT l.listing_key,l.remote_id,l.sku,l.evidence FROM inventory_listings l
            WHERE l.company_id=? AND l.provider=? AND l.observed_at>=? AND l.observed_at<?
                AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%'",
            [$company,$provider,gmdate('Y-m-d\TH:i:s',$previous),gmdate('Y-m-d\TH:i:s',$end+1)]);
        $reviews=null;
        foreach($rows as $row){
            // The exact listing can still be present under a disputed SKU.
            $reviews??=array_fill_keys(array_column($this->db->all(
                "SELECT event_key FROM inventory_change_events WHERE company_id=? AND state='catalog_review'",[$company]),'event_key'),true);
            if(isset($reviews[hash('sha256',"catalog-review\0".$provider."\0".$row['remote_id'])]))continue;
            if(isset($excluded[InventoryLiveSkuIdentity::normalize($row['sku'])]))continue;
            $evidence=json_decode($row['evidence'],true,64);
            if(!empty($evidence['identityVerified']))$this->readback($company,$provider,$row,$evidence,
                ['catalogPresent'=>['before'=>true,'after'=>false]],'removed');
        }
    }

    public function feed(int $company,string $provider): array
    {
        if($provider==='Shopify')return ['open'=>[],'recent'=>[]];
        $cutoff=FiestaParasutCards::migrationCutoff($this->db,$company);
        if($cutoff===0)return ['open'=>[],'recent'=>[]];
        $since=$cutoff===null?'':" AND created>='".gmdate('Y-m-d\TH:i:s',$cutoff)."'";
        $recent = $this->db->all("SELECT after_value AS payload,created FROM audit WHERE company_id=? AND action=? $since ORDER BY id DESC LIMIT 30",[$company,'catalog_observed:'.$provider]);
        $providerColumn=$this->db->mysql()?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.provider'))":"JSON_EXTRACT(payload,'$.provider')";
        $current=StockNotificationScope::currentOutbox($cutoff);
        $open = $this->db->all("SELECT payload,created FROM inventory_change_events e WHERE company_id=? AND state='catalog_review' AND $providerColumn=? AND $current ORDER BY created DESC",[$company,$provider]);
        $decode = static fn(array $row):array => [...json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR),'at'=>$row['created']];
        return ['open'=>array_map($decode,$open),'recent'=>array_map($decode,$recent)];
    }
}


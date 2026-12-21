<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only catalog suggestions. Never use aliases as GTINs, stock identities or evidence for a submission. */
final class HepsiburadaBarcodeDirectory
{
    public function __construct(private readonly Database $db){}

    private function key(int $company):string
    {
        return 'hb_catalog_barcodes:'.$company;
    }

    public function available(int $company):bool
    {
        if((new UpcomingPayoutStore($this->db))->fiesta()!==$company||
            !IntegrationImportSchema::tableAvailable($this->db,'application_preferences','preference_value'))return false;
        if($this->db->one('SELECT 1 FROM application_preferences WHERE preference_key=?',[$this->key($company)]))return true;
        return $this->db->one("SELECT 1 FROM inventory_listings WHERE company_id=? AND provider='Hepsiburada'
            AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",[$company])!==null;
    }

    private function identity(int $company,array $config):string
    {
        $version=MarketplaceStockJob::connectionVersion($this->db,$company,'hepsiburada');
        return HepsiburadaPublicationCheck::identity($this->db,$company,$version??0,$config)
            ??throw new \DomainException('Bu bağlantı için Hepsiburada barkodları kullanılamıyor.');
    }

    /** Only the offline collector can supply a complete read. Keep seller and selected-variant provenance distinct. */
    public function import(int $company,int $actor,array $config,array $snapshot):int
    {
        if(PHP_SAPI!=='cli')throw new \DomainException('Barkod dizini yalnızca aktarım göreviyle yenilenebilir.');
        HepsiburadaPublicationCheck::requireActor($this->db,$company,$actor);
        $identity=$this->identity($company,$config);
        $now=time();
        $start=$snapshot['startedAt']??null;
        $rows=$snapshot['rows']??null;
        if(!is_int($start)||$start<$now-86400||$start>$now+60||!is_array($rows)||!array_is_list($rows)||
            !$rows||count($rows)>10000||count($rows)!==($snapshot['expected']??null))
            throw new \DomainException('Hepsiburada okuması eksik veya güncel değil.');
        $items=[];
        $seen=[];
        foreach($rows as $row){
            $code=$row['code']??null;
            $page=$row['page']??null;
            $seller=$row['seller']??null;
            $at=$row['checkedAt']??null;
            $title=$row['title']??null;
            if(!is_string($code)||!preg_match('/^[A-Z0-9]{5,34}$/D',$code)||isset($seen[$code])||
                !is_string($title)||mb_strlen($title)>500||!is_int($at)||$at<$start||$at>$now+60||
                !is_array($seller)||!array_is_list($seller)||!is_array($page)||!array_is_list($page)||
                count($page)+count($seller)>256||($page&&(($row['variant']??null)!==$code||
                    !in_array($row['primary']??null,$page,true))))
                throw new \DomainException('Hepsiburada ürün kodu ve seçili seçenek doğrulanamadı.');
            $seen[$code]=true;
            foreach([...$seller,...$page] as $barcode){
                if(!is_string($barcode)||trim($barcode)!==$barcode||$barcode===''||mb_strlen($barcode)>128||
                    preg_match('/[\x00-\x1F\x7F]/',$barcode))
                    throw new \DomainException('Hepsiburada barkodunu kontrol edin.');
            }
            if($seller||$page)$items[]=compact('code','title','seller','page','at');
        }
        if(!$items)throw new \DomainException('Hepsiburada okuması barkod içermiyor.');
        $data=json_encode(compact('identity','start','items'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $key=$this->key($company);
        return $this->db->transaction(function()use($key,$data,$start,$items):int{
            $old=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            if($old){
                $previous=json_decode($old['preference_value'],true,16,JSON_THROW_ON_ERROR);
                if(($previous['start']??PHP_INT_MAX)>=$start)throw new \DomainException('Daha güncel veya aynı okuma kayıtlı.');
                $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',
                    [$data,gmdate('c'),$key]);
            }else{
                $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',
                    [$key,$data,gmdate('c')]);
            }
            return count($items);
        });
    }

    private static function eligible(array $evidence):bool
    {
        return ($evidence['identityVerified']??null)===true&&empty($evidence['deleted'])&&empty($evidence['catalogRemoved'])
            &&empty($evidence['stockHasVariants'])&&empty($evidence['pttIdentifierConflict'])&&empty($evidence['barcodeConflict']);
    }

    /** Treat identifiers as opaque strings. Do not infer a barcode from a SKU, model or listing ID. */
    private static function barcode(mixed $value):?string
    {
        if(!is_string($value)||$value===''||trim($value)!==$value||mb_strlen($value)>128||
            preg_match('/[\x00-\x1F\x7F]/',$value))return null;
        return $value;
    }

    /** Read the latest seller observations without touching the independently collected web snapshot. */
    private function sellerMatches(int $company,array $sources,int $now):array
    {
        if(!$sources)return [];
        $in=implode(',',array_fill(0,count($sources),'?'));
        $filters=[];
        foreach(['metadataBarcode','sourceBarcode','displayIdentifiers.barcode'] as $field){
            $value="JSON_EXTRACT(l.evidence,'$.$field')";
            if($this->db->mysql())$value="JSON_UNQUOTE($value)";
            $filters[]="$value IN ($in)";
        }
        $filter=implode(' OR ',$filters);
        $connection=$this->db->one("SELECT updated FROM records WHERE company_id=? AND kind='integration_hepsiburada'",[$company]);
        $connectedAt=strtotime($connection['updated']??'');
        if($connectedAt===false)return [];
        $rows=$this->db->run("SELECT l.evidence,l.observed_at FROM inventory_listings l
            WHERE l.company_id=? AND l.provider='Hepsiburada' AND l.remote_id NOT LIKE 'order-sku:%'
            AND ($filter) AND NOT EXISTS(SELECT 1 FROM inventory_removed_products r
                WHERE r.company_id=l.company_id AND r.product_key=l.product_key)",[$company,...$sources,...$sources,...$sources]);
        $matches=[];
        while($row=$rows->fetch()){
            $e=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            $code=$e['sourceCatalogId']??null;
            if(!is_string($code)||!preg_match('/^[A-Z0-9]{5,34}$/D',$code)||!self::eligible($e))continue;
            // The listing API keeps the seller's original barcode in a display-only field.
            $display=InventoryMarketplaceIdentifiers::capture($e);
            if((!empty($e['invoiceCatalogId'])&&$e['invoiceCatalogId']!==$code)||($display['catalogId']??$code)!==$code)continue;
            $source=self::barcode($e['sourceBarcode']??null);
            $reported=self::barcode($display['barcode']??null);
            if($source!==null&&$reported!==null&&$source!==$reported)continue;
            $direct=$source??$reported;
            $metadata=self::barcode($e['metadataBarcode']??null);
            if($metadata!==null&&$direct!==null&&$direct!==$metadata)continue;
            $barcode=$direct??$metadata;
            if($barcode===null||$barcode===$code||!in_array($barcode,$sources,true))continue;
            // A stock refresh cannot revalidate a barcode saved by an earlier product import.
            $date=$direct!==null?$row['observed_at']:($e['metadataAt']??null);
            $at=is_string($date)&&preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D',$date)
                ?strtotime($date):false;
            if(!$at||$at<0||$at>$now+60)$at=null;
            if($at!==null&&$at<$connectedAt)continue;
            $title=$e['metadataTitle']??$e['sourceTitle']??'';
            $title=is_string($title)?mb_substr(trim($title),0,500):'';
            $old=$matches[$code]['observations'][$barcode]??null;
            if(!$old||($old['at']??0)<($at??0))$matches[$code]['observations'][$barcode]=compact('barcode','at');
            if(!isset($matches[$code]['title'])||($matches[$code]['at']??0)<($at??0)){
                $matches[$code]['title']=$title;
                $matches[$code]['at']=$at;
            }
        }
        return $matches;
    }

    public function forProduct(int $company,array $config,string $product):array
    {
        $identity=$this->identity($company,$config);
        $saved=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$this->key($company)]);
        $index=$saved?json_decode($saved['preference_value'],true,16,JSON_THROW_ON_ERROR):['items'=>[],'start'=>null];
        if($saved&&($index['identity']??null)!==$identity)throw new \DomainException('Güncel mağaza bağlantısı için barkod dizinini yenileyin.');
        $card=InventoryProductContent::product($this->db,$company,$product);
        $sources=[];
        $barcode=self::barcode(trim((string)($card['barcode']??'')));
        if($barcode!==null)$sources[]=$barcode;
        $key=InventoryStockCard::productKeySql($this->db,'l');
        $rows=$this->db->all("SELECT l.evidence FROM inventory_listings l WHERE l.company_id=? AND $key=?
            AND l.remote_id NOT LIKE 'order-sku:%' AND l.provider<>'Shopify'",[$company,$card['product_key']??$product]);
        foreach($rows as $row){
            $e=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            if(!self::eligible($e))continue;
            $display=InventoryMarketplaceIdentifiers::capture($e);
            foreach([$e['sourceBarcode']??null,$e['metadataBarcode']??null,$e['catalogBarcode']??null,$e['barcode']??null,
                $e['pttEan']??null,$e['pttGtin']??null,$e['stockBarcode']??null,
                $display['barcode']??null,$display['ean']??null,$display['gtin']??null] as $value){
                $source=self::barcode($value);
                if($source!==null&&!in_array($source,$sources,true))$sources[]=$source;
            }
        }
        $now=time();
        $seller=$this->sellerMatches($company,$sources,$now);
        $snapshots=array_column($index['items'],null,'code');
        $items=[];
        foreach($seller+$snapshots as $code=>$_){
            $snapshot=$snapshots[$code]??null;
            $stored=$snapshot?array_values(array_unique([...$snapshot['seller'],...$snapshot['page']],SORT_STRING)):[];
            $snapshotMatches=array_values(array_intersect($sources,$stored));
            $observations=array_values($seller[$code]['observations']??[]);
            $sellerMatches=array_column($observations,'barcode');
            if(!$sellerMatches&&!$snapshotMatches)continue;
            $barcodes=array_values(array_unique([...$sellerMatches,...$stored],SORT_STRING));
            $matched=array_values(array_intersect($sources,$barcodes));
            $times=array_column($observations,'at');
            $sellerCheckedAt=$times&&!in_array(null,$times,true)?min($times):null;
            $snapshotAt=$snapshot['at']??null;
            $checkedAt=max($seller[$code]['at']??null,$snapshotMatches?$snapshotAt:null);
            $items[]=['code'=>(string)$code,'title'=>($seller[$code]['title']??'')?:($snapshot['title']??''),
                'matched'=>$matched,'barcodes'=>$barcodes,'checkedAt'=>$checkedAt,'stale'=>($checkedAt??0)<$now-1800,
                'sellerMatches'=>$sellerMatches,'sellerCheckedAt'=>$sellerCheckedAt,'sellerStale'=>($sellerCheckedAt??0)<$now-1800,
                'snapshotMatches'=>$snapshotMatches,'snapshotAt'=>$snapshotAt,'seller'=>$snapshot['seller']??[],'page'=>$snapshot['page']??[]];
        }
        return ['sources'=>$sources,'items'=>$items,'startedAt'=>$index['start']];
    }
}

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
        return IntegrationImportSchema::tableAvailable($this->db,'application_preferences','preference_value')
            && $this->db->one('SELECT 1 FROM application_preferences WHERE preference_key=?',[$this->key($company)])!==null;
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

    public function forProduct(int $company,array $config,string $product):array
    {
        $identity=$this->identity($company,$config);
        $saved=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$this->key($company)]);
        $index=$saved?json_decode($saved['preference_value'],true,16,JSON_THROW_ON_ERROR):[];
        if(($index['identity']??null)!==$identity)throw new \DomainException('Güncel mağaza bağlantısı için barkod dizinini yenileyin.');
        $card=InventoryProductContent::product($this->db,$company,$product);
        $sources=[];
        $barcode=trim((string)($card['barcode']??''));
        if($barcode!=='')$sources[]=$barcode;
        $key=InventoryStockCard::productKeySql($this->db,'l');
        $rows=$this->db->all("SELECT l.evidence FROM inventory_listings l WHERE l.company_id=? AND $key=?
            AND l.remote_id NOT LIKE 'order-sku:%' AND l.provider<>'Shopify'",[$company,$product]);
        foreach($rows as $row){
            $e=json_decode($row['evidence'],true,32,JSON_THROW_ON_ERROR);
            if(($e['identityVerified']??null)!==true||!empty($e['deleted'])||!empty($e['catalogRemoved'])||!empty($e['stockHasVariants']))continue;
            $source=$e['sourceBarcode']??null;
            if(is_string($source)&&trim($source)!==''&&!in_array($source,$sources,true))$sources[]=$source;
        }
        $items=[];
        foreach($index['items'] as $item){
            $barcodes=array_values(array_unique([...$item['seller'],...$item['page']],SORT_STRING));
            $matched=array_values(array_intersect($sources,$barcodes));
            if($matched)$items[]=['code'=>$item['code'],'title'=>$item['title'],'matched'=>$matched,'barcodes'=>$barcodes,
                'checkedAt'=>$item['at'],'seller'=>$item['seller'],'page'=>$item['page']];
        }
        return ['sources'=>$sources,'items'=>$items,'startedAt'=>$index['start']];
    }
}

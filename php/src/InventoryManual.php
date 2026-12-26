<?php
declare(strict_types=1);
namespace Omnigo;

/** A manually entered product uses the same merchant SKU as subsequent catalog offers. */
final class InventoryManual
{
    public function __construct(private Database $db){}
    public function create(int $company,array $input,int $actor):array
    {
        $fields=[];
        foreach(['title'=>500,'sku'=>180,'barcode'=>32,'brand'=>180,'model'=>180] as $field=>$limit){
            if(!is_string($input[$field]??''))throw new \InvalidArgumentException('Ürün bilgilerini kontrol edin.');
            $fields[$field]=trim($input[$field]??'');
            if(mb_strlen($fields[$field])>$limit)throw new \InvalidArgumentException('Ürün bilgisi çok uzun.');
        }
        if($fields['title']===''||$fields['sku']==='')throw new \InvalidArgumentException('Ürün adı ve stok kodu gereklidir.');
        if($fields['barcode']!==''&&!InventoryCatalog::validGtin($fields['barcode']))throw new \InvalidArgumentException('Barkod doğrulanamadı. Barkod yoksa alanı boş bırakın.');
        $readOnly=(new InventoryCommonStock($this->db))->enabled($company);
        $amount=$readOnly?null:($input['quantity']??null);$request=$input['requestId']??'';
        if((!$readOnly&&(!is_int($amount)||abs($amount)>100000000))||!is_string($request)||!preg_match('/^[a-zA-Z0-9-]{16,80}$/D',$request))throw new \InvalidArgumentException('Başlangıç stoğunu kontrol edin.');
        $connect=$input['connect']??null;
        if(!is_bool($connect))throw new \InvalidArgumentException('Takip şeklini seçin.');
        $providers=InventoryMatching::validateSelection($connect?($input['providers']??[]):[], $connect);
        $details=InventoryManualDetails::normalize($input['details']??[]);
        $category=$input['categoryId']??'';
        if(!is_string($category)||($category!==''&&!preg_match('/^[a-f0-9]{32}$/D',$category)))throw new \InvalidArgumentException('Mağaza kategorisini kontrol edin.');
        $descriptions=InventoryProductContent::descriptions($input['descriptions']??array_fill(0,6,''));
        $descriptionEntered=implode('',$descriptions)!=='';
        $profile=[];
        if(array_key_exists('publication',$input)){
            if(!InventoryWorkflow::enabled($this->db,$company)||$connect)
                throw new \DomainException('Detaylı ürün oluşturma bu mağaza için geçersiz.');
            $descriptions=array_map(InventoryDescriptionMarkup::clean(...),$descriptions);
            if($fields['brand']===''||$category===''||trim(strip_tags($descriptions[0]))==='')
                throw new \InvalidArgumentException('Marka, mağaza kategorisi ve ana açıklama gereklidir.');
            $profile=InventoryPublicationProfile::normalize($input['publication'],(new InventoryChannelTemplates($this->db))->channels($company));
        }
        $extras=$details||$category!==''||$descriptionEntered?[$details,$category,$descriptions]:[];
        $key=hash('sha256','manual:'.$request);$hash=hash('sha256',json_encode([$fields,$amount,$connect,$providers,$actor,...$extras,...($profile?[$profile]:[])],JSON_THROW_ON_ERROR));
        return TransactionRetry::run($this->db,function()use($company,$fields,$amount,$key,$hash,$actor,$connect,$providers,$details,$descriptions,$descriptionEntered,$category,$readOnly,$profile){
            if(!$readOnly)(new InventorySettings($this->db))->requireStore($company);
            $job=$this->db->one('SELECT enabled FROM inventory_jobs WHERE company_id=?'.$this->db->lock(),[$company]);
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))throw new \OutOfBoundsException('Müşteri bulunamadı.');
            if(!$job||!(int)$job['enabled'])throw new \DomainException('Bu müşterinin stok bölümü henüz etkin değil.');
            $old=$this->db->one('SELECT request_hash FROM inventory_manual_products WHERE company_id=? AND product_key=?',[$company,$key]);
            if($old){if(!hash_equals($old['request_hash'],$hash))throw new \DomainException('İşlem anahtarı farklı bir ürün için kullanılmış.');return ['key'=>$key,'replayed'=>true,...($profile?['purchasePriceCents'=>$profile['purchaseCents']]:[])];}
            $identity=InventoryLiveSkuIdentity::load($this->db,$company);
            if($this->db->one('SELECT product_key FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$identity->key($fields['sku'])]))
                throw new \DomainException('Bu stok kodunda kayıtlı ürün var. Mevcut ürünü kullanın.');
            $now=gmdate('c');
            $this->db->run('INSERT INTO inventory_products(company_id,product_key,title,sku,barcode,image_url,updated) VALUES(?,?,?,?,?,?,?)',[$company,$key,$fields['title'],$fields['sku'],$fields['barcode'],'',$now]);
            InventoryProductPosition::remember($this->db,$company,$key);
            $this->db->run('INSERT INTO inventory_manual_products(company_id,product_key,brand,model,request_hash) VALUES(?,?,?,?,?)',[$company,$key,$fields['brand'],$fields['model'],$hash]);
            if($category!=='')(new InventoryCategories($this->db))->assignNewCard($company,$key,$category);
            if($details||$descriptionEntered||$profile)InventoryProductContent::initialize($this->db,$company,$key,$details,$descriptions,$profile);
            if($amount!==null){
                $stock=new InventoryStock($this->db);
                $stock->write($company,$stock->product($company,$key),hash('sha256','manual-create:'.$key),'manual_create',$amount,$amount,$hash,$actor,'Manuel ürün başlangıç stoğu');
            }
            if($amount!==null&&(new InventorySettings($this->db))->preferences($company)['mode']==='horoz'){
                $this->db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment,manual_quantity) VALUES(?,?,0,?)',[$company,$key,$amount]);
                (new InventoryChangeEvents($this->db))->record($company,hash('sha256','manual-create:'.$key),$key,$actor,['events'=>['inventory_adjusted'],'stockMode'=>'horoz','productTitle'=>$fields['title'],'sku'=>$fields['sku'],'quantityBefore'=>null,'quantity'=>$amount,'delta'=>$amount,'movementKind'=>'manual_create']);
            }elseif($amount!==null){
                (new InventoryChangeEvents($this->db))->movement($company,hash('sha256','manual-create:'.$key),$key,$actor,[
                    'movementKind'=>'manual_create','stockMode'=>'store','quantity'=>$amount,'delta'=>$amount,
                ]);
            }
            (new InventoryImageQueue($this->db))->enqueue($company,$key);
            if($connect)(new InventoryMatching($this->db))->enqueue($company,$key,$providers);
            return ['key'=>$key,'quantity'=>$amount,'replayed'=>false,...($profile?['purchasePriceCents'=>$profile['purchaseCents']]:[])];
        });
    }
}

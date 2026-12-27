<?php
declare(strict_types=1);
namespace Omnigo;

/** Private product copy and ordered gallery, independent of the live stock card. */
final class InventoryProductContent
{
    public const TABLE='inventory_product_content';
    public function __construct(private Database $db,private InventoryImageFile $files){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run("CREATE TABLE IF NOT EXISTS ".self::TABLE." (company_id INT NOT NULL,product_key CHAR(64) NOT NULL,payload $text NOT NULL,version BIGINT NOT NULL,PRIMARY KEY(company_id,product_key))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }

    public static function initialize(Database $db,int $company,string $product,array $details,array $descriptions,array $profile=[]):void
    {
        $payload=json_encode(['details'=>$details,'descriptions'=>$descriptions,'images'=>[],...($profile?['publication'=>$profile]:[])],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $db->run('INSERT INTO '.self::TABLE.' (company_id,product_key,payload,version) VALUES (?,?,?,1)',[$company,$product,$payload]);
    }

    public static function details(Database $db,int $company,string $key):array
    {
        $row=$db->one('SELECT payload FROM '.self::TABLE.' WHERE company_id=? AND product_key=?',[$company,$key]);
        return $row?(json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR)['details']??[]):[];
    }

    public static function publicationProfile(Database $db,int $company,string $key):?array
    {
        $row=$db->one('SELECT payload FROM '.self::TABLE.' WHERE company_id=? AND product_key=?',[$company,$key]);
        return $row?(json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR)['publication']??null):null;
    }

    public static function product(Database $db,int $company,mixed $key):array
    {
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new \InvalidArgumentException('Ürün kimliğini kontrol edin.');
        return (new InventoryStock($db))->product($company,InventoryStockCard::primaryKey($db,$company,$key));
    }

    public static function descriptions(mixed $input):array
    {
        if(!is_array($input)||!array_is_list($input)||count($input)!==6)throw new \InvalidArgumentException('Ana ve beş ek açıklama alanını kontrol edin.');
        foreach($input as $value)if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>8000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$value))throw new \InvalidArgumentException('Her açıklama geçerli metin ve en fazla 8.000 karakter olmalı.');
        return $input;
    }

    private function stored(int $company,string $product):array
    {
        $row=$this->db->one('SELECT payload,version FROM '.self::TABLE.' WHERE company_id=? AND product_key=?',[$company,$product]);
        return $row?[...json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR),'version'=>(int)$row['version']]:['descriptions'=>array_fill(0,6,''),'images'=>[],'version'=>0];
    }

    public function read(int $company,mixed $key):array
    {
        $product=self::product($this->db,$company,$key)['product_key'];
        $data=$this->stored($company,$product);
        unset($data['uploadIds']);
        $data['images']=array_map(fn($id)=>['id'=>$id,'url'=>'/api/inventory/gallery-image?'.http_build_query(['company'=>$company,'productKey'=>$product,'image'=>$id])],$data['images']);
        return $data;
    }

    public function configuration(int $company,mixed $key):array
    {
        $card=self::product($this->db,$company,$key);
        $data=$this->stored($company,$card['product_key']);
        $batchEnabled=InventoryWorkflow::enabled($this->db,$company);
        $fiesta=$batchEnabled&&(new UpcomingPayoutStore($this->db))->fiesta()===$company;
        $assisted=$fiesta&&empty($data['variants']);
        $hb=HepsiburadaPublicationDefaults::read($this->db,$company,$card,$assisted);
        $defaults=$assisted?MarketplaceListingDefaults::read($this->db,$company,$card,$hb,$data):[];
        if(isset($defaults['hepsiburada']))$hb['prefill']=array_replace($defaults['hepsiburada'],$hb['prefill']);
        return ['version'=>$data['version'],'variants'=>$data['variants']??[],'listingDrafts'=>array_values($data['listingDrafts']??[]),
            'batchPublicationEnabled'=>$batchEnabled,
            ...($batchEnabled?['publicationProduct'=>['origin'=>$data['details']['origin']??'','image'=>$data['images'][0]??null,
                'folderSelectionEnabled'=>empty($data['variants'])&&$fiesta,
                'description'=>$data['descriptions'][0]??'','images'=>$data['images'],'profile'=>$data['publication']??null,'details'=>$data['details']??[]]]:[]),
            'hepsiburadaPublication'=>$hb,
            ...($defaults?['listingDefaults'=>$defaults]:[]),
            'sellerFieldSchema'=>($company===1||$batchEnabled)?ListingDraftFields::schema($fiesta):[],
            'channels'=>(new InventoryChannelTemplates($this->db))->preview($company,$card['product_key'],$data['descriptions'])];
    }

    public function configure(int $company,mixed $key,array $input):array
    {
        $version=$input['version']??null;$section=$input['section']??null;
        if(!is_int($version)||$version<0||!in_array($section,['variants','listingDraft','newListingDrafts','publicationSettings'],true))
            throw new \InvalidArgumentException('Ürün sürümünü ve işlem türünü kontrol edin.');
        TransactionRetry::run($this->db,function()use($company,$key,$input,$version,$section){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $card=self::product($this->db,$company,$key);$product=$card['product_key'];
            (new InventoryVisibility($this->db))->requireVisible($company,$product);
            $data=$this->stored($company,$product);
            if($data['version']!==$version)throw new \DomainException('Ürün bilgileri değişti. Kartı yeniden açıp tekrar deneyin.');
            $publicationEnabled=InventoryWorkflow::enabled($this->db,$company);
            if($section==='variants')$data['variants']=InventoryProductConfiguration::variants($input['variants']??null,$card);
            elseif($section==='publicationSettings'){
                if(!$publicationEnabled||empty($data['publication']))
                    throw new \DomainException('Bu kartta detaylı ürün ayarı bulunmuyor.');
                $data['publication']=InventoryPublicationProfile::normalize(
                    [...$data['publication'],...($data['publication']['priceInput']??[]),
                        'providers'=>$input['providers']??null,'active'=>$input['active']??null],
                    (new InventoryChannelTemplates($this->db))->channels($company)
                );
            }else{
                $batch=$section==='newListingDrafts';
                if($batch&&!$publicationEnabled)
                    throw new \OutOfBoundsException('Toplu ilan taslağı bu mağazada etkin değil.');
                $entries=$batch?($input['drafts']??null):[$input['draft']??null];
                if(!is_array($entries)||!array_is_list($entries)||!$entries||count($entries)>11)
                    throw new \InvalidArgumentException('Kaydedilecek pazaryeri taslaklarını kontrol edin.');
                $channels=(new InventoryChannelTemplates($this->db))->channels($company);
                $schema=($company===1||$publicationEnabled)
                    ?ListingDraftFields::schema($publicationEnabled&&(new UpcomingPayoutStore($this->db))->fiesta()===$company):null;
                foreach($entries as $entry){
                    $draft=InventoryProductConfiguration::draft($entry,$channels);
                    $provider=$draft['provider'];
                    if($batch&&!in_array($provider,[...MarketplacePublicationQueue::PROVIDERS,...DirectListingPublication::PROVIDERS],true))
                        throw new \InvalidArgumentException('Bu pazaryeri toplu taslak hazırlamayı desteklemiyor.');
                    if($batch&&isset($data['listingDrafts'][$provider]))
                        throw new \DomainException('Bu pazaryerinin taslağı zaten var. Mevcut taslağı düzenleyin.');
                    if($publicationEnabled)$draft['description']=InventoryDescriptionMarkup::clean($draft['description']);
                    if($provider==='n11'&&isset($data['publication']['n11Discount']))$draft['n11Discount']=$data['publication']['n11Discount'];
                    $prepared=self::channelDraft($schema,$draft,$entry,$data['listingDrafts'][$provider]??[]);
                    // A still-open draft can submit removed photos even after the gallery version was refreshed.
                    foreach(['submissionFields','publicationDraft'] as $section){
                        if(!isset($entry[$section],$prepared[$section]))continue;
                        $fields=$prepared[$section];
                        foreach([...($fields['images']??[]),$fields['image']??''] as $ref){
                            if(str_starts_with($ref,'gallery:')&&!in_array(substr($ref,8),$data['images'],true))
                                throw new \DomainException('Seçili görsel bu ürünün galerisinde bulunamadı. Görselleri tekrar seçin.');
                        }
                    }
                    $data['listingDrafts'][$provider]=$prepared;
                }
            }
            $this->save($company,$product,$version,$data);
        });
        return $this->configuration($company,$key);
    }

    private static function channelDraft(?array $schema,array $draft,array $input,array $previous):array
    {
        $provider=$draft['provider'];
        if($schema!==null&&array_key_exists('sellerFields',$input)){
            $draft['sellerFields']=ListingDraftFields::values($provider,$input['sellerFields'],$schema);
        }elseif(isset($previous['sellerFields'])){
            $draft['sellerFields']=$previous['sellerFields'];
        }
        if(in_array($provider,DirectListingPublication::PROVIDERS,true)){
            $oldPublication=$previous['publicationDraft']??[];
            $incoming=$input['publicationDraft']??$oldPublication;
            if(is_array($incoming)&&!array_key_exists('images',$incoming)&&
                isset($oldPublication['images'])&&($incoming['image']??null)===($oldPublication['image']??'')){
                $incoming['images']=$oldPublication['images'];
            }
            if($provider==='ciceksepeti'&&is_array($incoming)&&!array_key_exists('sellerBarcode',$incoming)&&isset($oldPublication['sellerBarcode']))
                $incoming['sellerBarcode']=$oldPublication['sellerBarcode'];
            $publication=DirectListingPublication::draftFields($incoming,$provider);
            if($draft['categoryId']===($previous['categoryId']??null)&&!empty($input['publicationDraft']['waitingForFields']))
                $publication['fields']=$previous['publicationDraft']['fields']??[];
            $draft['publicationDraft']=$publication;
        }
        if(in_array($provider,MarketplacePublicationQueue::PROVIDERS,true)){
            $fields=InventoryProductConfiguration::submissionFields($input['submissionFields']??$previous['submissionFields']??[]);
            if($fields)$draft['submissionFields']=$fields;
        }
        return $draft;
    }

    private function save(int $company,string $product,int $version,array $data):void
    {
        unset($data['version']);
        $payload=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if($version===0)$this->db->run('INSERT INTO '.self::TABLE.' (company_id,product_key,payload,version) VALUES (?,?,?,1)',[$company,$product,$payload]);
        else $this->db->run('UPDATE '.self::TABLE.' SET payload=?,version=version+1 WHERE company_id=? AND product_key=?',[$payload,$company,$product]);
    }

    public function image(int $company,mixed $key,mixed $id):string
    {
        $card=self::product($this->db,$company,$key);
        if(!in_array($id,$this->stored($company,$card['product_key'])['images'],true))throw new \OutOfBoundsException('Ürün görseli bulunamadı.');
        return $this->files->read($company,$id);
    }

    /** Remove only deleted local references from editable drafts. Keep submitted payloads intact. */
    private static function detachPhotos(array $drafts,array $removed):array
    {
        $refs=array_map(static fn(string $id):string=>'gallery:'.$id,$removed);
        foreach($drafts as $provider=>$draft){
            foreach(['submissionFields','publicationDraft'] as $section){
                $fields=$draft[$section]??null;
                if(!is_array($fields))continue;
                if(is_array($fields['images']??null)){
                    $fields['images']=array_values(array_filter($fields['images'],static fn($value)=>!in_array($value,$refs,true)));
                }
                if(in_array($fields['image']??null,$refs,true))$fields['image']=$fields['images'][0]??'';
                $drafts[$provider][$section]=$fields;
            }
        }
        return $drafts;
    }

    public function update(int $company,mixed $key,int $version,?array $descriptions,array $images,?string $upload=null,mixed $uploadId=null):array
    {
        if(!array_is_list($images)||count($images)>12||count(array_unique($images,SORT_REGULAR))!==count($images))throw new \InvalidArgumentException('En fazla 12 farklı görsel kullanılabilir.');
        if($uploadId!==null&&(!is_string($uploadId)||!preg_match('/^[a-f0-9-]{36}$/D',$uploadId)||$upload===null))
            throw new \InvalidArgumentException('Görsel yükleme anahtarı geçersiz.');
        $safe=$upload===null?null:InventoryImageFile::normalize($upload,1800);
        $new=$safe===null?null:$this->files->write($company,$safe);
        $removed=[];
        try{
            $removed=TransactionRetry::run($this->db,function()use($company,$key,$version,$descriptions,$images,$new,$uploadId){
                $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
                $card=self::product($this->db,$company,$key);$product=$card['product_key'];
                (new InventoryVisibility($this->db))->requireVisible($company,$product);
                $old=$this->stored($company,$product);
                if($uploadId!==null&&isset($old['uploadIds'][$uploadId]))return [$new];
                if($old['version']!==$version)throw new \DomainException('Ürün içeriği değişti. Kartı yeniden açıp tekrar deneyin.');
                if($new!==null){
                    $images=[...$old['images'],$new];
                    if(count($images)>12)throw new \DomainException('Bu ürünün galerisi dolu.');
                }
                foreach($images as $id)if(!is_string($id)||($id!==$new&&!in_array($id,$old['images'],true)))throw new \InvalidArgumentException('Bu ürüne ait olmayan görsel kullanılamaz.');
                if($descriptions!==null&&isset($old['publication']))$descriptions=array_map(InventoryDescriptionMarkup::clean(...),$descriptions);
                $old['uploadIds']=array_intersect($old['uploadIds']??[],$images);
                if($uploadId!==null)$old['uploadIds'][$uploadId]=$new;
                $removed=array_diff($old['images'],$images);
                if($removed&&!empty($old['listingDrafts']))$old['listingDrafts']=self::detachPhotos($old['listingDrafts'],$removed);
                $this->save($company,$product,$version,[...$old,'descriptions'=>$descriptions??$old['descriptions'],'images'=>$images]);
                return $removed;
            });
        }catch(\Throwable $error){if($new!==null)$this->files->remove($company,$new);throw $error;}
        foreach($removed as $id)$this->files->remove($company,$id);
        return $this->read($company,$key);
    }
}

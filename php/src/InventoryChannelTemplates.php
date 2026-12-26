<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryChannelTemplates
{
    public const TABLE='inventory_channel_templates';
    public function __construct(private Database $db){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run("CREATE TABLE IF NOT EXISTS ".self::TABLE." (company_id INT NOT NULL,category_key CHAR(32) NOT NULL,provider VARCHAR(32) NOT NULL,title VARCHAR(500) NOT NULL,description $text NOT NULL,version BIGINT NOT NULL,PRIMARY KEY(company_id,category_key,provider))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }

    public function channels(int $company):array
    {
        $workflow=InventoryWorkflow::enabled($this->db,$company);
        $mapping=$workflow&&$company!==1&&(new UpcomingPayoutStore($this->db))->fiesta()===$company;
        $channels=[];
        foreach((new CustomerMarketplaces($this->db))->listing($company) as $item){
            if(!$item['selected']&&!$item['configured'])continue;
            // Koçtaş resolves an existing catalogue offer by EAN, not by seller category.
            $eligible=$mapping&&$item['selected']&&$item['configured']&&!$item['hidden']&&$item['provider']!=='koctas';
            $channels[]=['id'=>$item['provider'],'label'=>$item['name'],...($eligible?['categoryMapping'=>true]:[])];
        }
        if($workflow){
            foreach((new DirectMarketplaceConnections($this->db))->listing($company) as $item)
                if(in_array($item['provider'],DirectListingPublication::PROVIDERS,true)&&$item['selected']&&$item['configured']&&!$item['hidden'])
                    $channels[]=['id'=>$item['provider'],'label'=>$item['name'],'direct'=>true,...($mapping?['categoryMapping'=>true]:[])];
        }
        return $channels;
    }

    /** Restrict choices without changing saved drafts, mapping rules or existing transfer jobs. */
    public function visibleChannels(int $company,?array $channels=null):array
    {
        $enabled=array_fill_keys(CustomerMarketplaces::activeNames($this->db,$company),true);
        return array_values(array_filter($channels??$this->channels($company),static fn(array $channel):bool=>isset($enabled[$channel['label']])));
    }

    private function category(int $company,mixed $key):string
    {
        if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new \InvalidArgumentException('Kategori seçimini kontrol edin.');
        if(!$this->db->one('SELECT 1 FROM inventory_categories WHERE company_id=? AND category_key=?',[$company,$key]))throw new \OutOfBoundsException('Kategori bu mağazada bulunamadı.');
        return $key;
    }

    private function read(int $company,string $category,string $provider):?array
    {
        $row=$this->db->one('SELECT title,description,version FROM '.self::TABLE.' WHERE company_id=? AND category_key=? AND provider=?',[$company,$category,$provider]);
        return $row?[...$row,'version'=>(int)$row['version']]:null;
    }

    public function list(int $company,mixed $key):array
    {
        $category=$this->category($company,$key);
        return array_map(function($channel)use($company,$category){
            return [...$channel,...($this->read($company,$category,$channel['id'])??['title'=>'[name]','description'=>'[description]','version'=>0])];
        },$this->visibleChannels($company));
    }

    public function save(int $company,array $data):array
    {
        $category=$this->category($company,$data['categoryId']??null);$provider=$data['provider']??null;
        if(!in_array($provider,array_column($this->channels($company),'id'),true))throw new \InvalidArgumentException('Bu mağazanın pazaryerlerinden birini seçin.');
        $title=$data['title']??null;$description=$data['description']??null;$version=$data['version']??null;
        if(!is_string($title)||trim($title)===''||!mb_check_encoding($title,'UTF-8')||mb_strlen($title,'UTF-8')>500||!is_string($description)||!mb_check_encoding($description,'UTF-8')||mb_strlen($description,'UTF-8')>8000||!is_int($version)||$version<0)
            throw new \InvalidArgumentException('Başlık ve açıklama şablonunu kontrol edin.');
        return TransactionRetry::run($this->db,function()use($company,$category,$provider,$title,$description,$version){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $current=$this->read($company,$category,$provider);
            if(($current['version']??0)!==$version)throw new \DomainException('Şablon değişti. Kategoriyi yeniden açıp tekrar deneyin.');
            if($current)$this->db->run('UPDATE '.self::TABLE.' SET title=?,description=?,version=version+1 WHERE company_id=? AND category_key=? AND provider=?',[$title,$description,$company,$category,$provider]);
            else $this->db->run('INSERT INTO '.self::TABLE.' (company_id,category_key,provider,title,description,version) VALUES (?,?,?,?,?,1)',[$company,$category,$provider,$title,$description]);
            return ['version'=>$version+1];
        });
    }

    public function preview(int $company,mixed $key,array $descriptions):array
    {
        $product=InventoryProductContent::product($this->db,$company,$key);
        $categories=new InventoryCategories($this->db);
        $path=$categories->assignment($company,$product['product_key'])['categoryId'];
        $channels=$this->channels($company);
        $lookup=array_column($categories->list($company,$channels),null,'id');
        $variables=['[name]'=>$product['title'],'[sku]'=>$product['sku'],'[barcode]'=>$product['barcode'],'[description]'=>$descriptions[0]];
        for($i=1;$i<6;$i++)$variables['[description'.$i.']']=$descriptions[$i];
        return array_map(function($channel)use($company,$path,$lookup,$variables){
            $template=null;
            for($key=$path;isset($lookup[$key]);$key=$lookup[$key]['parentId']){
                if($lookup[$key]['active']&&($template=$this->read($company,$key,$channel['id']))!==null)break;
            }
            $mapped=$lookup[$path]??null;
            return [...$channel,'categoryId'=>($mapped['active']??false)?($mapped['terms']['channels'][$channel['id']]['categoryId']??''):'','templateCategory'=>$template?$lookup[$key]['path']:'',
                'title'=>self::render($template['title']??'[name]',$variables,500),'description'=>self::render($template['description']??'[description]',$variables,8000)];
        },$channels);
    }

    private static function render(string $template,array $variables,int $limit):string
    {
        $parts=preg_split('/(\[(?:name|sku|barcode|description[1-5]?)\])/',$template,-1,PREG_SPLIT_DELIM_CAPTURE);
        $result='';
        foreach($parts as $part){
            $text=mb_substr($variables[$part]??$part,0,$limit,'UTF-8');
            $result.=$text;$limit-=mb_strlen($text,'UTF-8');
            if($limit===0)break;
        }
        return $result;
    }
}

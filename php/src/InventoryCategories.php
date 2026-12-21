<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryCategories
{
    public const TABLES=['inventory_categories','inventory_category_cards','inventory_category_terms'];

    public function __construct(private Database $db){}

    public static function install(Database $db):void
    {
        $suffix=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run('CREATE TABLE IF NOT EXISTS inventory_category_terms (company_id INT NOT NULL,category_key CHAR(32) NOT NULL,payload TEXT NOT NULL,PRIMARY KEY(company_id,category_key))'.$suffix);
        $db->run('CREATE TABLE IF NOT EXISTS inventory_categories (company_id INT NOT NULL,category_key CHAR(32) NOT NULL,parent_key CHAR(32) NOT NULL,name VARCHAR(120) NOT NULL,name_key CHAR(64) NOT NULL,position INT NOT NULL,active INT NOT NULL,version BIGINT NOT NULL,PRIMARY KEY(company_id,category_key),UNIQUE(company_id,parent_key,name_key))'.$suffix);
        $db->run('CREATE TABLE IF NOT EXISTS inventory_category_cards (company_id INT NOT NULL,product_key CHAR(64) NOT NULL,category_key CHAR(32) NOT NULL,version BIGINT NOT NULL,PRIMARY KEY(company_id,product_key))'.$suffix);
    }

    private static function key(mixed $key,int $length,bool $allowEmpty=false):string
    {
        if(!is_string($key)||!($allowEmpty&&$key===''||strlen($key)===$length&&ctype_xdigit($key)&&$key===strtolower($key)))
            throw new \InvalidArgumentException('Kategori veya ürün kimliğini kontrol edin.');
        return $key;
    }

    private function rows(int $company,bool $withCounts=false):array
    {
        $categories=$this->db->all('SELECT category_key,parent_key,name,position,active,version FROM inventory_categories WHERE company_id=? ORDER BY position,name,category_key',[$company]);
        $counts=$withCounts?array_column($this->db->all("SELECT c.category_key,COUNT(*) quantity FROM inventory_category_cards c JOIN inventory_products p ON p.company_id=c.company_id AND p.product_key=c.product_key WHERE c.company_id=? AND TRIM(p.sku)<>'' AND ".InventoryStockCard::primaryProductSql($this->db).' AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key) GROUP BY c.category_key',[$company]),'quantity','category_key'):[];
        $rows=[];
        foreach($categories as $row){
            $id=$row['category_key'];
            $rows[$id]=['id'=>$id,'parentId'=>$row['parent_key'],'name'=>$row['name'],'position'=>(int)$row['position'],'active'=>(bool)$row['active'],'version'=>(int)$row['version'],'count'=>(int)($counts[$id]??0)];
        }
        return $rows;
    }

    public function list(int $company,?array $activeChannels=null):array
    {
        $children=[];
        foreach($this->rows($company,true) as $row)$children[$row['parentId']][]=$row;
        $ordered=[];
        $terms=($company===1||(new UpcomingPayoutStore($this->db))->fiesta()===$company)
            ?array_column($this->db->all('SELECT category_key,payload FROM inventory_category_terms WHERE company_id=?',[$company]),'payload','category_key'):[];
        $allowed=null;
        if($terms&&$company!==1){
            $activeChannels??=(new InventoryChannelTemplates($this->db))->channels($company);
            $allowed=array_column(array_filter($activeChannels,static fn($row)=>!empty($row['categoryMapping'])),null,'id');
        }
        $visit=static function(string $id,int $depth,string $prefix)use(&$visit,&$ordered,$children):int{
            $count=0;
            foreach($children[$id]??[] as $row){
                $path=$prefix===''?$row['name']:$prefix.' / '.$row['name'];
                $index=count($ordered);$ordered[]=[...$row,'depth'=>$depth,'path'=>$path];
                $total=$row['count']+$visit($row['id'],$depth+1,$path);
                $ordered[$index]['count']=$total;$count+=$total;
            }
            return $count;
        };
        $visit('',0,'');
        foreach($ordered as &$item)if(isset($terms[$item['id']])){
            $stored=json_decode($terms[$item['id']],true,16,JSON_THROW_ON_ERROR);
            if($allowed===null)$item['terms']=$stored;
            elseif($visible=array_intersect_key($stored['channels'],$allowed))$item['terms']=['channels'=>$visible];
        }
        return $ordered;
    }

    public function subtree(int $company,mixed $value):array
    {
        $id=self::key($value,32);$rows=$this->rows($company);
        if(!isset($rows[$id]))throw new \OutOfBoundsException('Kategori bu mağazada bulunamadı.');
        $children=[];
        foreach($rows as $row)$children[$row['parentId']][]=$row['id'];
        $ids=[$id];
        for($offset=0;isset($ids[$offset]);$offset++)array_push($ids,...($children[$ids[$offset]]??[]));
        return $ids;
    }

    public function save(int $company,array $data):array
    {
        $id=self::key($data['id']??'',32,true);
        $parent=self::key($data['parentId']??'',32,true);
        $name=is_string($data['name']??null)?trim($data['name']):'';
        $position=$data['position']??0;$active=$data['active']??true;$version=$data['version']??0;
        if($name===''||!preg_match('/^[^\p{C}]{1,120}$/uD',$name)||!is_int($position)||$position<0||$position>999999||!is_bool($active)||!is_int($version))
            throw new \InvalidArgumentException('Kategori adı, sıra ve durum bilgilerini kontrol edin.');
        return TransactionRetry::run($this->db,function()use($company,$id,$parent,$name,$position,$active,$version,$data){
            $this->lockCompany($company);$rows=$this->rows($company);
            if($id!==''&&!isset($rows[$id]))throw new \OutOfBoundsException('Kategori bu mağazada bulunamadı.');
            if($id!==''&&$rows[$id]['version']!==$version)throw new \DomainException('Kategori değişti. Listeyi yenileyip tekrar deneyin.');
            if($id===''&&count($rows)>=500)throw new \DomainException('Bir mağazada en fazla 500 kategori oluşturulabilir.');
            for($key=$parent;$key!=='';$key=$rows[$key]['parentId']){
                if(!isset($rows[$key]))throw new \OutOfBoundsException('Üst kategori bu mağazada bulunamadı.');
                if($key===$id)throw new \DomainException('Bir kategori kendisinin veya alt kategorisinin altına taşınamaz.');
            }
            $nameKey=hash('sha256',mb_strtolower(strtr($name,['I'=>'ı','İ'=>'i']),'UTF-8'));
            if($this->db->one('SELECT category_key FROM inventory_categories WHERE company_id=? AND parent_key=? AND name_key=? AND category_key<>?',[$company,$parent,$nameKey,$id]))
                throw new \DomainException('Bu üst kategori altında aynı adlı bir kategori var.');
            if($id!==''){
                $this->db->run('UPDATE inventory_categories SET parent_key=?,name=?,name_key=?,position=?,active=?,version=version+1 WHERE company_id=? AND category_key=?',[$parent,$name,$nameKey,$position,(int)$active,$company,$id]);
                if(array_key_exists('terms',$data))$this->saveTerms($company,$id,$data['terms']);
                return ['id'=>$id,'version'=>$version+1];
            }
            $key=bin2hex(random_bytes(16));
            $this->db->run('INSERT INTO inventory_categories (company_id,category_key,parent_key,name,name_key,position,active,version) VALUES (?,?,?,?,?,?,?,1)',[$company,$key,$parent,$name,$nameKey,$position,(int)$active]);
            if(array_key_exists('terms',$data))$this->saveTerms($company,$key,$data['terms']);
            return ['id'=>$key,'version'=>1];
        });
    }

    private function saveTerms(int $company,string $key,mixed $terms):void
    {
        if($terms instanceof \stdClass)$terms=(array)$terms;
        if(is_array($terms)&&($terms['channels']??null) instanceof \stdClass)$terms['channels']=(array)$terms['channels'];
        if(!is_array($terms)||!is_array($terms['channels']??null))throw new \InvalidArgumentException('Kategori ayarlarını kontrol edin.');
        $mappingOnly=$company!==1;
        if($mappingOnly&&(!$terms['channels']||array_diff_key($terms,['channels'=>true])||(new UpcomingPayoutStore($this->db))->fiesta()!==$company))
            throw new \InvalidArgumentException('Bu mağazada yalnız pazaryeri kategori kodları eşleştirilebilir.');
        $cost=$terms['shippingCents']??null;
        if($cost!==null&&(!is_int($cost)||$cost<0||$cost>100000000000))throw new \InvalidArgumentException('Kargo maliyetini kontrol edin.');
        $available=(new InventoryChannelTemplates($this->db))->channels($company);
        $allowed=array_column($mappingOnly?array_filter($available,static fn($row)=>!empty($row['categoryMapping'])):$available,'id');
        $previous=$this->db->one('SELECT payload FROM inventory_category_terms WHERE company_id=? AND category_key=?',[$company,$key]);
        $channels=$previous?json_decode($previous['payload'],true,16,JSON_THROW_ON_ERROR)['channels']:[];
        foreach($terms['channels'] as $provider=>$entry){
            if($entry instanceof \stdClass)$entry=(array)$entry;
            if(!in_array($provider,$allowed,true)||!is_array($entry))throw new \InvalidArgumentException('Mağazanın pazaryeri seçimini kontrol edin.');
            if($mappingOnly&&array_keys($entry)!==['categoryId'])throw new \InvalidArgumentException('Yalnız pazaryeri kategori kodunu girin.');
            $code=$entry['categoryId']??'';$rate=$entry['commissionBasisPoints']??null;
            if(!is_string($code)||!preg_match('/^[^\p{C}]{0,120}$/uD',$code)||($rate!==null&&(!is_int($rate)||$rate<0||$rate>10000)))throw new \InvalidArgumentException('Kategori kodunu ve komisyon oranını kontrol edin.');
            if($mappingOnly){
                if(trim($code)==='')unset($channels[$provider]);
                else $channels[$provider]=['categoryId'=>trim($code)];
            }else $channels[$provider]=['categoryId'=>trim($code),'commissionBasisPoints'=>$rate];
        }
        $payload=json_encode(['channels'=>$channels,...($mappingOnly?[]:['shippingCents'=>$cost])],JSON_THROW_ON_ERROR);
        if($previous)$this->db->run('UPDATE inventory_category_terms SET payload=? WHERE company_id=? AND category_key=?',[$payload,$company,$key]);
        else $this->db->run('INSERT INTO inventory_category_terms (payload,company_id,category_key) VALUES (?,?,?)',[$payload,$company,$key]);
    }

    private function cardKey(int $company,mixed $input):string
    {
        $key=InventoryStockCard::primaryKey($this->db,$company,self::key($input,64));
        if(!$this->db->one('SELECT 1 FROM inventory_products WHERE company_id=? AND product_key=?',[$company,$key]))
            throw new \OutOfBoundsException('Ürün bu mağazada bulunamadı.');
        return $key;
    }

    private function assigned(int $company,string $key):array
    {
        $row=$this->db->one('SELECT category_key,version FROM inventory_category_cards WHERE company_id=? AND product_key=?',[$company,$key]);
        return ['categoryId'=>$row['category_key']??'','version'=>(int)($row['version']??0)];
    }

    public function assignment(int $company,mixed $product):array
    {
        return $this->assigned($company,$this->cardKey($company,$product));
    }

    public function assign(int $company,array $data):array
    {
        $category=self::key($data['categoryId']??null,32,true);$version=$data['version']??null;
        return TransactionRetry::run($this->db,function()use($company,$data,$category,$version){
            $this->lockCompany($company);$key=$this->cardKey($company,$data['productKey']??null);
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            $previous=$this->assigned($company,$key);
            if($previous['categoryId']===$category)return $previous;
            if($previous['version']!==$version)throw new \DomainException('Ürünün kategorisi değişti. Kartı yeniden açıp tekrar deneyin.');
            if($category!=='')$this->requireActiveCategory($company,$category);
            if($version===0)$this->db->run('INSERT INTO inventory_category_cards (company_id,product_key,category_key,version) VALUES (?,?,?,1)',[$company,$key,$category]);
            else $this->db->run('UPDATE inventory_category_cards SET category_key=?,version=version+1 WHERE company_id=? AND product_key=?',[$category,$company,$key]);
            return ['categoryId'=>$category,'version'=>$version+1];
        });
    }

    /** Called inside the new card transaction while the company row is locked. */
    public function assignNewCard(int $company,string $key,string $category):void
    {
        $this->requireActiveCategory($company,$category);
        $this->db->run('INSERT INTO inventory_category_cards (company_id,product_key,category_key,version) VALUES (?,?,?,1)',[$company,$key,$category]);
    }

    private function requireActiveCategory(int $company,string $category):void
    {
        if(!$this->db->one('SELECT 1 FROM inventory_categories WHERE company_id=? AND category_key=? AND active=1',[$company,$category]))
            throw new \OutOfBoundsException('Etkin kategori bu mağazada bulunamadı.');
    }

    private function lockCompany(int $company):void
    {
        if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))
            throw new \OutOfBoundsException('Mağaza bulunamadı.');
    }
}

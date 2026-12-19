<?php
declare(strict_types=1);
namespace Omnigo;

final class InventoryPurchaseImport
{
    public const EVENT='purchase_price_import_completed';
    private const ROW_LIMIT=2500;
    private const APPLY_BATCH=100;
    private const FIELDS=['sku'=>180,'barcode'=>32,'title'=>500];

    public function __construct(private Database $db){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $suffix=$db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
        $db->run("CREATE TABLE IF NOT EXISTS inventory_purchase_imports
            (company_id INT NOT NULL, import_id VARCHAR(32) NOT NULL, actor_id INT NOT NULL, payload $text NOT NULL,
            PRIMARY KEY(company_id,import_id))".$suffix);
    }

    public function preview(int $company,array $input,array $actor):array
    {
        $this->requireAdmin($actor);
        $source=$input['rows']??null;
        if(!is_array($source)||!array_is_list($source)||!count($source)||count($source)>self::ROW_LIMIT)
            throw new \InvalidArgumentException('Excel dosyasında 1 ile '.self::ROW_LIMIT.' arasında ürün satırı olmalı.');
        $rows=[];
        foreach($source as $line){
            if(!is_array($line))throw new \InvalidArgumentException('Excel satır bilgisi geçersiz.');
            $amount=$line['amountCents']??null;
            $row=['id'=>count($rows)+1,'amountCents'=>is_int($amount)&&$amount>=0&&$amount<=100000000000?$amount:null];
            if(($line['manualIdentity']??false)===true)$this->hold($row,'Hücrede formül veya farklı veri türü var. Stok kartını onaylayın.');
            foreach(self::FIELDS as $field=>$limit)$row[$field]=$this->value($line[$field]??'',$limit);
            $row['source']=$this->value($line['source']??(string)$row['id'],120);
            $rows[]=$row;
        }
        $id=bin2hex(random_bytes(16));
        $report=$this->prepare($rows,$this->cards($company));
        $filename=$this->value($input['filename']??'Excel',240);
        $this->db->run('INSERT INTO inventory_purchase_imports(company_id,import_id,actor_id,payload) VALUES(?,?,?,?)',
            [$company,$id,(int)$actor['id'],json_encode(['filename'=>$filename,'rows'=>$report,'revision'=>0],JSON_THROW_ON_ERROR)]);
        return $this->read($company,$id,$actor);
    }

    public function read(int $company,mixed $id,array $actor):array
    {
        $this->requireAdmin($actor);
        return $this->response($this->find($company,$id),$actor);
    }

    public function search(int $company,mixed $id,mixed $query,array $actor):array
    {
        $this->requireAdmin($actor);
        $this->requireOwner($this->find($company,$id),$actor);
        $query=InventoryLiveSkuIdentity::normalize($this->value($query,180));
        if(mb_strlen($query)<2)throw new \InvalidArgumentException('Aramak için en az iki karakter girin.');
        $items=[];
        foreach($this->cards($company) as $card){
            foreach(array_keys(self::FIELDS) as $field){
                if(mb_strpos(InventoryLiveSkuIdentity::normalize($card[$field]),$query)===false)continue;
                $items[]=$card;
                break;
            }
            if(count($items)===20)break;
        }
        return ['items'=>$items];
    }

    public function apply(int $company,mixed $id,array $input,array $actor):array
    {
        $this->requireAdmin($actor);
        $automatic=$input['automatic']??false;
        $approval=$input['approval']??null;
        if(!is_bool($automatic)||$automatic===($approval!==null))
            throw new \InvalidArgumentException('Aktarılacak işlemi seçin.');
        return TransactionRetry::run($this->db,function()use($company,$id,$actor,$automatic,$approval){
            (new InventorySettings($this->db))->ensureJob($company);
            $this->db->one('SELECT company_id FROM inventory_jobs WHERE company_id=?'.$this->db->lock(),[$company]);
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $record=$this->find($company,$id,true);
            $this->requireOwner($record,$actor);
            $report=json_decode($record['payload'],true,32,JSON_THROW_ON_ERROR);
            $before=array_column($report['rows'],null,'id');
            $cards=$this->cards($company);
            $rows=$this->prepare($report['rows'],$cards);
            $selected=[];
            if($automatic){
                foreach($rows as $i=>&$row){
                    $prior=$before[$row['id']];
                    if($row['state']!=='ready')continue;
                    if($prior['state']==='ready'&&$row['candidate']===$prior['candidate']){
                        if(count($selected)<self::APPLY_BATCH)$selected[$i]=$row['candidate'];
                        continue;
                    }
                    $this->hold($row,'Stok kartı veya fiyatı değişti. Güncel ürünü kontrol edip onaylayın.');
                }
                unset($row);
            }else{
                if(!is_array($approval)||!is_int($approval['row']??null)||!is_string($approval['productKey']??null)
                    ||!is_string($approval['fingerprint']??null)||!is_int($approval['priceVersion']??null))
                    throw new \InvalidArgumentException('Onaylanacak satırı ve stok kartını seçin.');
                $i=$approval['row']-1;
                $row=$rows[$i]??null;
                $card=$cards[$approval['productKey']]??null;
                if(!$row||!$card)throw new \OutOfBoundsException('Excel satırı veya stok kartı bulunamadı.');
                if($row['state']==='applied')return $this->response($record,$actor);
                if($row['state']!=='review'||$card['fingerprint']!==$approval['fingerprint']||$card['priceVersion']!==$approval['priceVersion'])
                    throw new \DomainException('Satır, stok kartı veya fiyat değişti. Güncel kaydı kontrol edip yeniden onaylayın.');
                foreach($rows as $j=>$related){
                    if($i===$j)continue;
                    if(($related['appliedProduct']['key']??null)===$card['key']||($related['candidate']['key']??null)===$card['key'])
                        throw new \DomainException('Bu stok kartı aynı dosyadaki başka bir satıra bağlı. Doğru satırı kontrol edin.');
                }
                $selected[$i]=$card;
            }
            $service=new InventoryPurchasePrices($this->db);
            $taxByProduct=InventoryPurchaseTax::forKeys($this->db,$company,array_column($selected,'key'));
            foreach($selected as $i=>$card){
                $row=&$rows[$i];
                $tax=$taxByProduct[$card['key']]??null;
                $price=$service->save($company,[
                    'productKey'=>$card['key'],'requestId'=>'price-import-'.$id.'-'.$row['id'],
                    'amountCents'=>$row['amountCents'],'version'=>$card['priceVersion'],
                    ...($tax===null?[]:['vatBasis'=>'included','vatRateBasisPoints'=>$tax['purchaseVatRateBasisPoints']]),
                ],$actor,false);
                $row['appliedProduct']=$card;
                $row['state']='applied';
                $row['reason']=$price['changed']?'Alış fiyatı kaydedildi.':'Alış fiyatı zaten günceldi.';
                unset($row);
            }
            $counts=$this->counts($rows);
            $more=$automatic&&$counts['ready']>0;
            if($selected||$report['revision']===0||$report['rows']!==$rows){
                $report['rows']=$rows;
                $revision=++$report['revision'];
                $this->db->run('UPDATE inventory_purchase_imports SET payload=? WHERE company_id=? AND import_id=?',
                    [json_encode($report,JSON_THROW_ON_ERROR),$company,$id]);
                if(!$more)(new InventoryChangeEvents($this->db))->record($company,hash('sha256','price-import:'.$id.':'.$revision),
                    $selected?reset($selected)['key']:str_repeat('0',64),(int)$actor['id'],
                    ['events'=>[self::EVENT],'section'=>'inventory','view'=>'inventory','purchaseImportId'=>$id,
                        'revision'=>$revision,'counts'=>$counts]);
            }
            return $more?['continue'=>true,'counts'=>$counts]:$this->read($company,$id,$actor);
        });
    }

    private function prepare(array $rows,array $cards):array
    {
        $index=[];
        foreach($cards as $key=>$card){
            foreach(array_keys(self::FIELDS) as $field){
                $value=InventoryLiveSkuIdentity::normalize($card[$field]);
                if($value!=='')$index[$field][$value][]=$key;
            }
        }
        $targets=[];
        foreach($rows as $i=>&$row){
            if(($row['state']??'')==='applied'){
                $targets[$row['appliedProduct']['key']][]=$i;
                continue;
            }
            $held=$row['held']??false;
            $row['candidate']=null;
            $row['suggestions']=[];
            if($row['amountCents']===null){
                $row['state']='invalid';
                $row['reason']='Alış fiyatı okunamadı. Excel hücresini kontrol edin.';
                continue;
            }
            $hits=[];
            foreach(array_keys(self::FIELDS) as $field){
                if($row[$field]!=='')$hits[$field]=$index[$field][InventoryLiveSkuIdentity::normalize($row[$field])]??[];
            }
            $suggested=array_values(array_unique(array_merge([], ...array_values($hits))));
            $row['suggestions']=array_map(fn($key)=>$cards[$key],array_slice($suggested,0,8));
            $identity=array_intersect_key($hits,['sku'=>true,'barcode'=>true]);
            $common=$identity?array_intersect(...array_values($identity)):[];
            $key=count($common)===1?reset($common):null;
            $unique=$key!==null&&max(array_map('count',$identity))===1;
            if($unique&&(!isset($hits['title'])||in_array($key,$hits['title'],true))&&!$held){
                $row['candidate']=$cards[$key];
                $row['state']='ready';
                $row['reason']='Stok kartı doğrulandı.';
                $targets[$key][]=$i;
            }else{
                $row['state']='review';
                $row['reason']=$held?$row['reason']:($suggested?'Ürün bilgileri tek bir stok kartını doğrulamadı.':'Eşleşen stok kartı bulunamadı.');
            }
        }
        unset($row);
        foreach($targets as $indices){
            if(count($indices)<2)continue;
            foreach($indices as $i){
                if($rows[$i]['state']!=='applied')$this->hold($rows[$i],'Aynı stok kartı dosyada birden fazla satırda var. Doğru satırı onaylayın.');
            }
        }
        return $rows;
    }

    private function hold(array &$row,string $reason):void
    {
        $row['state']='review';
        $row['reason']=$reason;
        $row['held']=true;
        $row['candidate']=null;
    }

    private function cards(int $company):array
    {
        $profile=CustomerSetupSelection::profile($this->db,$company);
        [$primary,$params]=InventoryStockCard::primaryProductFilter($this->db,$profile);
        $cards=[];
        foreach($this->db->all("SELECT p.product_key,p.sku,p.barcode,p.title,COALESCE(c.version,0) AS price_version
            FROM inventory_products p
            LEFT JOIN inventory_purchase_prices c ON c.company_id=p.company_id AND c.product_key=p.product_key
            LEFT JOIN inventory_removed_products r ON r.company_id=p.company_id AND r.product_key=p.product_key
            WHERE p.company_id=? AND r.product_key IS NULL AND $primary ORDER BY p.product_key",[$company,...$params]) as $row){
            $identity=array_intersect_key($row,self::FIELDS);
            $cards[$row['product_key']]=['key'=>$row['product_key'],...$identity,'priceVersion'=>(int)$row['price_version'],
                'fingerprint'=>hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR))];
        }
        return $cards;
    }

    private function find(int $company,mixed $id,bool $lock=false):array
    {
        if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \InvalidArgumentException('Aktarım kimliği geçersiz.');
        return $this->db->one('SELECT * FROM inventory_purchase_imports WHERE company_id=? AND import_id=?'.($lock?$this->db->lock():''),[$company,$id])
            ??throw new \OutOfBoundsException('Alış fiyatı aktarımı bu mağazada bulunamadı.');
    }

    private function response(array $record,array $actor):array
    {
        $report=json_decode($record['payload'],true,32,JSON_THROW_ON_ERROR);
        return ['id'=>$record['import_id'],...$report,'counts'=>$this->counts($report['rows']),
            'canApply'=>(int)$record['actor_id']===(int)$actor['id']];
    }

    private function counts(array $rows):array
    {
        return array_replace(['applied'=>0,'ready'=>0,'review'=>0,'invalid'=>0],array_count_values(array_column($rows,'state')));
    }

    private function requireAdmin(array $actor):void
    {
        if(($actor['role']??null)!=='admin'||(int)($actor['id']??0)<=0)throw new \DomainException('Bu işlemi Omnigo yöneticisi yapabilir.');
    }

    private function requireOwner(array $record,array $actor):void
    {
        if((int)$record['actor_id']!==(int)$actor['id'])throw new \DomainException('Bu dosyanın satırlarını yalnız yükleyen yönetici onaylayabilir.');
    }

    private function value(mixed $value,int $limit):string
    {
        if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit)
            throw new \InvalidArgumentException('Excel dosyasındaki hücre içeriği izin verilen uzunluğu aşıyor.');
        return trim($value);
    }
}

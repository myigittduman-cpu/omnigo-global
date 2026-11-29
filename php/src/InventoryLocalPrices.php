<?php
declare(strict_types=1);
namespace Omnigo;

/** Bu fiyatlar yalnız Omnigo içindir; katalog, maliyet ve pazaryeri kuyruklarına yazılmaz. */
final class InventoryLocalPrices
{
    public function __construct(private Database $db){}
    public static function install(Database $db):void
    {
        $db->run('CREATE TABLE IF NOT EXISTS inventory_local_prices (company_id INT NOT NULL,product_key VARCHAR(64) NOT NULL,provider VARCHAR(32) NOT NULL,amount_cents BIGINT,version BIGINT NOT NULL DEFAULT 1,actor_id INT NOT NULL,updated VARCHAR(35) NOT NULL,PRIMARY KEY(company_id,product_key,provider))'.($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }
    public function read(int $company,string $key):array
    {
        if(!IntegrationImportSchema::tableAvailable($this->db,'inventory_local_prices','version'))return [];
        $result=[];
        foreach($this->db->all('SELECT provider,amount_cents,version,updated FROM inventory_local_prices WHERE company_id=? AND product_key=?',[$company,$key]) as $row)$result[$row['provider']]=['amountCents'=>$row['amount_cents']===null?null:(int)$row['amount_cents'],'version'=>(int)$row['version'],'updated'=>$row['updated']];
        return $result;
    }
    public function save(int $company,array $input,array $actor):array
    {
        Security::admin($actor);
        $key=$input['productKey']??null;$provider=$input['provider']??null;$amount=$input['amountCents']??null;$version=$input['version']??null;$request=$input['requestId']??null;
        if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)||!is_string($provider)||!in_array($provider,InventoryCatalog::PROVIDERS,true)
            ||!array_key_exists('amountCents',$input)||($amount!==null&&(!is_int($amount)||$amount<0||$amount>100000000000))
            ||!is_int($version)||$version<0||!is_string($request)||!preg_match('/^[a-zA-Z0-9-]{16,64}$/D',$request))throw new \InvalidArgumentException('Ürünü, pazaryerini ve ürün bazlı fiyatı kontrol edin.');
        if(!IntegrationImportSchema::tableAvailable($this->db,'inventory_local_prices','version'))throw new \DomainException('Ürün bazlı fiyat alanı henüz hazır değil.');
        $id='local:'.$request;$hash=hash('sha256',json_encode([$key,$provider,$amount,$version,(int)$actor['id']],JSON_THROW_ON_ERROR));
        return TransactionRetry::run($this->db,function()use($company,$key,$provider,$amount,$version,$id,$hash,$actor){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $oldRequest=$this->db->one('SELECT request_hash,result FROM inventory_price_requests WHERE company_id=? AND request_id=?',[$company,$id]);
            if($oldRequest){if(!hash_equals($oldRequest['request_hash'],$hash))throw new \DomainException('Aynı işlem kimliğiyle farklı fiyat kaydedilemez.');return [...json_decode($oldRequest['result'],true,16,JSON_THROW_ON_ERROR),'replayed'=>true];}
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            if(!$this->db->one("SELECT product_key FROM inventory_listings WHERE company_id=? AND product_key=? AND provider=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 1",[$company,$key,$provider]))throw new \OutOfBoundsException('Bu ürünün seçili pazaryerinde kaydı bulunamadı.');
            $old=$this->db->one('SELECT amount_cents,version FROM inventory_local_prices WHERE company_id=? AND product_key=? AND provider=?'.$this->db->lock(),[$company,$key,$provider]);
            if((int)($old['version']??0)!==$version)throw new \DomainException('Ürün bazlı fiyat başka bir oturumda değişti. Pencereyi yeniden açın.');
            $previous=$old&&$old['amount_cents']!==null?(int)$old['amount_cents']:null;$changed=$previous!==$amount;$next=$version+(int)$changed;$now=gmdate('c');
            if($changed){
                if($old)$this->db->run('UPDATE inventory_local_prices SET amount_cents=?,version=?,actor_id=?,updated=? WHERE company_id=? AND product_key=? AND provider=?',[$amount,$next,$actor['id'],$now,$company,$key,$provider]);
                else $this->db->run('INSERT INTO inventory_local_prices(company_id,product_key,provider,amount_cents,version,actor_id,updated) VALUES(?,?,?,?,?,?,?)',[$company,$key,$provider,$amount,$next,$actor['id'],$now]);
                $this->db->run('INSERT INTO audit(user_id,company_id,action,before_value,after_value,created) VALUES(?,?,?,?,?,?)',[$actor['id'],$company,'Omnigo ürün bazlı fiyat',json_encode(['productKey'=>$key,'provider'=>$provider,'amountCents'=>$previous]),json_encode(['productKey'=>$key,'provider'=>$provider,'amountCents'=>$amount]),$now]);
            }
            $result=['productKey'=>$key,'provider'=>$provider,'amountCents'=>$amount,'version'=>$next,'updated'=>$now,'changed'=>$changed,'replayed'=>false];
            $this->db->run('INSERT INTO inventory_price_requests(company_id,request_id,request_hash,result) VALUES(?,?,?,?)',[$company,$id,$hash,json_encode($result,JSON_THROW_ON_ERROR)]);
            return $result;
        });
    }
}

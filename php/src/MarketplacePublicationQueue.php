<?php
declare(strict_types=1);
namespace Omnigo;

/** Durable per-store, per-channel, per-barcode requests. A timed-out POST is never replayed. */
final class MarketplacePublicationQueue
{
    private const TABLE='marketplace_publications';
    public function __construct(private Database $db,private ?\Closure $connection=null,private ?TrendyolListingPublication $gateway=null){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE." (company_id INT NOT NULL,provider VARCHAR(32) NOT NULL,barcode VARCHAR(40) NOT NULL,product_key VARCHAR(64) NOT NULL,
            actor_id INT NOT NULL,connection_version INT NOT NULL,payload $text NOT NULL,state VARCHAR(20) NOT NULL,receipt VARCHAR(100) NOT NULL,
            due BIGINT NOT NULL,created BIGINT NOT NULL,PRIMARY KEY(company_id,provider,barcode))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }

    public function ready():bool{return IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'state');}

    public function status(int $company,string $product):?array
    {
        if(!$this->ready())return null;
        return $this->db->one('SELECT provider,barcode,state,receipt FROM '.self::TABLE.' WHERE company_id=? AND product_key=? ORDER BY created DESC LIMIT 1',[$company,$product]);
    }

    public function enqueue(int $company,string $key,int $actor,array $input):array
    {
        if(!$this->ready())throw new \DomainException('Yeni ilan aktarım tablosu henüz hazır değil.');
        if(($input['provider']??null)!=='trendyol'||($input['confirmed']??null)!==true||!is_int($input['version']??null))
            throw new \InvalidArgumentException('Trendyol ilanı ve gönderim onayı gerekiyor.');
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$input){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $card=InventoryProductContent::product($this->db,$company,$key);
            $key=$card['product_key'];
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            $connection=$this->db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_trendyol'",[$company]);
            if(!$connection||empty($this->configuration($company)['enabled']))throw new \DomainException('Mağazanın doğrudan Trendyol bağlantısı etkin değil.');
            $content=(new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images')))->configuration($company,$key);
            if($content['version']!==$input['version'])throw new \DomainException('İlan taslağı değişti. Kartı yeniden açıp tekrar deneyin.');
            if($content['variants'])throw new \DomainException('İlk canlı gönderim tek barkodlu ürünleri destekler.');
            $draft=array_column($content['listingDrafts'],null,'provider')['trendyol']??null;
            if(!$draft)throw new \DomainException('Önce Trendyol ilan taslağını kaydedin.');
            $payload=TrendyolListingPayload::fromDraft($card,$draft,$input['origin']??null,$input['images']??null);
            $barcode=$payload['barcode'];
            $existing=$this->db->one('SELECT product_key,provider,barcode,state,receipt FROM '.self::TABLE." WHERE company_id=? AND provider='trendyol' AND barcode=?",[$company,$barcode]);
            if($existing){
                if($existing['product_key']!==$key)throw new \DomainException('Bu barkod için başka bir stok kartından ilan isteği bulunuyor.');
                unset($existing['product_key']);
                return $existing;
            }
            $now=time();
            $this->db->run('INSERT INTO '.self::TABLE." (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created) VALUES (?,'trendyol',?,?,?,?,?,'queued','',?,?)",
                [$company,$barcode,$key,$actor,(int)$connection['version'],json_encode($payload,JSON_THROW_ON_ERROR),$now,$now]);
            return ['provider'=>'trendyol','barcode'=>$barcode,'state'=>'queued','receipt'=>''];
        });
    }

    public function tick(int $deadline):bool
    {
        if(!$this->ready()||time()+4>=$deadline)return false;
        $now=time();
        $row=TransactionRetry::run($this->db,function()use($now){
            $row=$this->db->one('SELECT * FROM '.self::TABLE." WHERE state IN ('queued','waiting','sending') AND due<=? ORDER BY due,created LIMIT 1".$this->db->lock(),[$now]);
            if($row)$this->record($row,$row['state']==='queued'?'sending':$row['state'],$row['receipt'],$now+90);
            return $row;
        });
        if(!$row)return false;
        $company=(int)$row['company_id'];$barcode=$row['barcode'];$receipt=$row['receipt'];
        if($row['state']==='sending'){
            $this->record($row,'uncertain','',0);
            return true;
        }
        $state='rejected';$due=0;
        try{
            $version=$this->db->one("SELECT version FROM records WHERE company_id=? AND kind='integration_trendyol'",[$company]);
            $config=$this->configuration($company);
            if((int)($version['version']??-1)!==(int)$row['connection_version']||empty($config['enabled']))
                throw new \DomainException('İlan gönderilirken mevcut bağlantı doğrulanamadı.');
            $gateway=$this->gateway??new TrendyolListingPublication();
            if($row['state']==='queued'){
                $actor=(int)$row['actor_id'];
                $role=$this->db->one('SELECT role FROM users WHERE id=?',[$actor])['role']??null;
                if($role!=='admin'||!(new Security($this->db,[]))->active($actor)||$now-(int)$row['created']>1800)
                    throw new \DomainException('İlanı gönderen hesap veya işlem süresi doğrulanamadı.');
                (new CustomerPermissions($this->db,$company))->require(['id'=>$actor,'role'=>$role],'inventory');
                (new InventoryVisibility($this->db))->requireVisible($company,$row['product_key']);
                $receipt=$gateway->submit($config,json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR),$deadline);
                $state='waiting';$due=$now+60;
            }else{
                $state=$gateway->review($config,$receipt,$barcode,$deadline);
                if($state==='waiting')$due=$now+180;
            }
        }catch(MarketplaceStockFailure $failure){
            if($failure->uncertain)$state='uncertain';
            elseif($row['state']==='waiting'||$failure->retryable){
                $state=$row['state'];$due=$now+max(60,$failure->retryAfter);
            }
        }catch(\Throwable $failure){
            if($row['state']==='waiting')$state='uncertain';
            error_log('Omnigo ilan aktarımı: '.get_class($failure));
        }
        if($state==='waiting'&&$now-(int)$row['created']>82800){$state='uncertain';$due=0;}
        $this->record($row,$state,$receipt,$due);
        return true;
    }

    private function configuration(int $company):array
    {
        if($this->connection)return ($this->connection)($company);
        return (new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'))->get($company,'trendyol')??[];
    }

    private function record(array $row,string $state,string $receipt,int $due):void
    {
        $this->db->run('UPDATE '.self::TABLE.' SET state=?,receipt=?,due=? WHERE company_id=? AND provider=? AND barcode=?',
            [$state,$receipt,$due,$row['company_id'],$row['provider'],$row['barcode']]);
    }
}

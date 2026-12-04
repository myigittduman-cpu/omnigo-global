<?php
declare(strict_types=1);
namespace Omnigo;

/** Durable per-store, per-channel, per-barcode requests. A timed-out POST is never replayed. */
final class MarketplacePublicationQueue
{
    public const PROVIDERS=['trendyol','n11'];
    private const TABLE='marketplace_publications';
    public function __construct(private Database $db,private ?\Closure $connection=null,private ?TrendyolListingPublication $gateway=null,
        private ?N11ListingPublication $n11Gateway=null){}

    public static function install(Database $db):void
    {
        $text=$db->mysql()?'LONGTEXT':'TEXT';
        $db->run('CREATE TABLE IF NOT EXISTS '.self::TABLE." (company_id INT NOT NULL,provider VARCHAR(32) NOT NULL,barcode VARCHAR(40) NOT NULL,product_key VARCHAR(64) NOT NULL,
            actor_id INT NOT NULL,connection_version INT NOT NULL,payload $text NOT NULL,state VARCHAR(20) NOT NULL,receipt VARCHAR(100) NOT NULL,
            due BIGINT NOT NULL,created BIGINT NOT NULL,PRIMARY KEY(company_id,provider,barcode))".($db->mysql()?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':''));
    }

    public function ready():bool{return IntegrationImportSchema::tableAvailable($this->db,self::TABLE,'state');}

    public function status(int $company,string $product,string $provider='trendyol'):?array
    {
        if(!$this->ready())return null;
        return $this->db->one('SELECT provider,barcode,state,receipt FROM '.self::TABLE.' WHERE company_id=? AND product_key=? AND provider=? ORDER BY created DESC LIMIT 1',[$company,$product,$provider]);
    }

    public function connectionStatus(int $company,string $provider):?string
    {
        $connection=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        if(!$connection||empty($this->configuration($company,$provider)['enabled']))
            return 'Mağazanın doğrudan pazaryeri bağlantısı etkin değil.';
        if($provider==='n11'){
            $row=$this->db->one("SELECT payload FROM records WHERE company_id=? AND kind='n11_publication_access'",[$company]);
            $approval=json_decode($row['payload']??'null',true);
            if(($approval['approved']??null)!==true||($approval['connectionVersion']??null)!==(int)$connection['version']||
                ($approval['integrator']??null)!=='omnigo_dev')
                return 'Bu mağazada omnigo_dev için n11 ilan gönderim yetkisi henüz doğrulanmadı.';
        }
        return null;
    }

    public function enqueue(int $company,string $key,int $actor,array $input):array
    {
        if(!$this->ready())throw new \DomainException('Yeni ilan aktarım tablosu henüz hazır değil.');
        $provider=$input['provider']??null;
        if(!in_array($provider,self::PROVIDERS,true)||($input['confirmed']??null)!==true||!is_int($input['version']??null))
            throw new \InvalidArgumentException('Pazaryeri ilanı ve gönderim onayı gerekiyor.');
        return TransactionRetry::run($this->db,function()use($company,$key,$actor,$input,$provider){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $card=InventoryProductContent::product($this->db,$company,$key);
            $key=$card['product_key'];
            (new InventoryVisibility($this->db))->requireVisible($company,$key);
            $connection=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
            if($problem=$this->connectionStatus($company,$provider))throw new \DomainException($problem);
            $content=(new InventoryProductContent($this->db,new InventoryImageFile(dirname(__DIR__).'/storage/inventory-images')))->configuration($company,$key);
            if($content['version']!==$input['version'])throw new \DomainException('İlan taslağı değişti. Kartı yeniden açıp tekrar deneyin.');
            if($content['variants'])throw new \DomainException('İlk canlı gönderim tek barkodlu ürünleri destekler.');
            $draft=array_column($content['listingDrafts'],null,'provider')[$provider]??null;
            if(!$draft)throw new \DomainException('Önce seçili pazaryerinin ilan taslağını kaydedin.');
            $payload=$provider==='n11'
                ?N11ListingPublication::payload($card,$draft,$input['preparingDay']??null,$input['images']??null)
                :TrendyolListingPayload::fromDraft($card,$draft,$input['origin']??null,$input['images']??null);
            $barcode=$payload['barcode'];
            $existing=$this->db->one('SELECT product_key,provider,barcode,state,receipt FROM '.self::TABLE.' WHERE company_id=? AND provider=? AND barcode=?',[$company,$provider,$barcode]);
            $now=time();
            if($existing){
                if($existing['product_key']!==$key)throw new \DomainException('Bu barkod için başka bir stok kartından ilan isteği bulunuyor.');
                if($provider==='n11'&&$existing['state']==='rejected'){
                    $this->db->run('UPDATE '.self::TABLE." SET actor_id=?,connection_version=?,payload=?,state='queued',receipt='',due=?,created=? WHERE company_id=? AND provider=? AND barcode=?",
                        [$actor,(int)$connection['version'],json_encode($payload,JSON_THROW_ON_ERROR),$now,$now,$company,$provider,$barcode]);
                    return ['provider'=>$provider,'barcode'=>$barcode,'state'=>'queued','receipt'=>''];
                }
                unset($existing['product_key']);
                return $existing;
            }
            $this->db->run('INSERT INTO '.self::TABLE." (company_id,provider,barcode,product_key,actor_id,connection_version,payload,state,receipt,due,created) VALUES (?,?,?,?,?,?,?,'queued','',?,?)",
                [$company,$provider,$barcode,$key,$actor,(int)$connection['version'],json_encode($payload,JSON_THROW_ON_ERROR),$now,$now]);
            return ['provider'=>$provider,'barcode'=>$barcode,'state'=>'queued','receipt'=>''];
        });
    }

    public function tick(int $deadline):bool
    {
        if(!$this->ready()||time()+4>=$deadline)return false;
        $now=time();
        $row=TransactionRetry::run($this->db,function()use($now){
            $row=$this->db->one('SELECT * FROM '.self::TABLE." WHERE state IN ('queued','waiting','action_required','sending') AND due<=? ORDER BY due,created LIMIT 1".$this->db->lock(),[$now]);
            if($row)$this->record($row,$row['state']==='queued'?'sending':$row['state'],$row['receipt'],$now+90);
            return $row;
        });
        if(!$row)return false;
        $company=(int)$row['company_id'];$provider=$row['provider'];$barcode=$row['barcode'];$receipt=$row['receipt'];
        $reviewing=in_array($row['state'],['waiting','action_required'],true);
        if($row['state']==='sending'){
            $this->record($row,'uncertain','',0);
            return true;
        }
        $state='rejected';$due=0;
        try{
            $version=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
            if(!in_array($provider,self::PROVIDERS,true)||(int)($version['version']??-1)!==(int)$row['connection_version']||$this->connectionStatus($company,$provider)!==null)
                throw new \DomainException('İlan gönderilirken mevcut bağlantı doğrulanamadı.');
            $config=$this->configuration($company,$provider);
            $gateway=$provider==='n11'?($this->n11Gateway??new N11ListingPublication()):($this->gateway??new TrendyolListingPublication());
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            if($row['state']==='queued'){
                $actor=(int)$row['actor_id'];
                $role=$this->db->one('SELECT role FROM users WHERE id=?',[$actor])['role']??null;
                if($role!=='admin'||!(new Security($this->db,[]))->active($actor)||$now-(int)$row['created']>1800)
                    throw new \DomainException('İlanı gönderen hesap veya işlem süresi doğrulanamadı.');
                (new CustomerPermissions($this->db,$company))->require(['id'=>$actor,'role'=>$role],'inventory');
                (new InventoryVisibility($this->db))->requireVisible($company,$row['product_key']);
                $receipt=$gateway->submit($config,$payload,$deadline);
                $state='waiting';$due=$now+60;
            }else{
                $state=$gateway instanceof N11ListingPublication
                    ?$gateway->review($config,$receipt,$barcode,$deadline,$payload)
                    :$gateway->review($config,$receipt,$barcode,$deadline);
                if(in_array($state,['waiting','action_required'],true))$due=$now+180;
            }
        }catch(MarketplaceStockFailure $failure){
            if($failure->uncertain)$state='uncertain';
            elseif($reviewing||$failure->retryable){
                $state=$row['state'];$due=$now+max(60,$failure->retryAfter);
            }
        }catch(\Throwable $failure){
            if($reviewing)$state='uncertain';
            error_log('Omnigo ilan aktarımı: '.get_class($failure));
        }
        if($state==='waiting'&&$now-(int)$row['created']>82800){$state='uncertain';$due=0;}
        if($state==='action_required'&&$now-(int)$row['created']>82800)$due=PHP_INT_MAX;
        $this->record($row,$state,$receipt,$due);
        return true;
    }

    private function configuration(int $company,string $provider):array
    {
        if($this->connection)return ($this->connection)($company,$provider);
        return (new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'))->get($company,$provider)??[];
    }

    private function record(array $row,string $state,string $receipt,int $due):void
    {
        $this->db->run('UPDATE '.self::TABLE.' SET state=?,receipt=?,due=? WHERE company_id=? AND provider=? AND barcode=?',
            [$state,$receipt,$due,$row['company_id'],$row['provider'],$row['barcode']]);
    }
}

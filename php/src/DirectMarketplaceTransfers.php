<?php
declare(strict_types=1);
namespace Omnigo;

/** Schedule store-scoped order and catalogue reads. */
final class DirectMarketplaceTransfers
{
    public const LABELS=['amazontr'=>'Amazon Türkiye','ciceksepeti'=>'Çiçeksepeti','mediamarkt'=>'MediaMarkt Türkiye'];

    public function __construct(private Database $db,private DirectMarketplaceStore $store){}

    public static function jobs(string $provider): array
    {
        return ['orders'=>self::LABELS[$provider],'stock'=>self::LABELS[$provider].' Stok'];
    }

    public static function jobNames(): array
    {
        return array_merge(...array_map(static fn(string $provider)=>array_values(self::jobs($provider)),array_keys(self::LABELS)));
    }

    public static function adapters(Database $db,DirectMarketplaceStore $store): array
    {
        $result=[];
        foreach(self::LABELS as $provider=>$label){
            foreach(self::jobs($provider) as $type=>$job)$result[$job]=new DirectMarketplaceSyncAdapter($db,$store,$provider,$type);
        }
        return $result;
    }

    public function start(int $company,string $provider,int $expected,array $actor): array
    {
        Security::admin($actor);
        return TransactionRetry::run($this->db,function()use($company,$provider,$expected){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $record=$this->store->read($company,$provider);
            $config=$record['fields']??[];
            if(($record['version']??null)!==$expected||!isset($config[DirectMarketplaceConnections::PROVIDERS[$provider]['fields'][0][0]])){
                Http::fail(409,'Güncel API bilgilerini kaydedip yeniden deneyin.');
            }
            if($reason=$this->unavailable($company,$provider,$config))Http::fail($reason[0],$reason[1]);
            return $this->schedule($company,$provider);
        });
    }

    /** Called inside the connection-save transaction, with the store row locked. */
    public function afterCredentialsSaved(int $company,string $provider,array $config):array
    {
        if($reason=$this->unavailable($company,$provider,$config)){
            return ['message'=>'API bilgileri kaydedildi. '.$reason[1],'transfer'=>$this->status($company,$provider)];
        }
        $result=$this->schedule($company,$provider);
        $result['message']='API bilgileri kaydedildi. '.$result['message'];
        return $result;
    }

    private function unavailable(int $company,string $provider,array $config):?array
    {
        if($provider==='ciceksepeti'&&($config['environment']??null)!=='production'){
            return [409,'Canlı aktarım için Çiçeksepeti API ortamını Canlı olarak kaydedin.'];
        }
        if($provider==='amazontr'&&empty($config['sellerId'])){
            return [409,'Amazon stok aktarımı için Satıcı Kimliği alanını kaydedin.'];
        }
        if(!CustomerSetupSelection::hasLive($this->db,$company,'orders')||
            !CustomerSetupSelection::hasLive($this->db,$company,'inventory')||
            !(new InventorySettings($this->db))->marketplaceEnabled($company)){
            return [409,'Mağazanın çalışma kapsamında sipariş ve pazaryeri stok aktarımı etkin olmalıdır.'];
        }
        if(!RecentOrderSchema::available($this->db)||
            !IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_jobs','company_id')){
            return [503,'Sipariş veya stok aktarım tablosu şu anda hazır değil.'];
        }
        return null;
    }

    private function schedule(int $company,string $provider):array
    {
        $queue=new SyncQueue($this->db);
        $insert=$this->db->mysql()?'INSERT IGNORE':'INSERT OR IGNORE';
        $this->db->run("$insert INTO inventory_catalog_jobs(company_id,provider,next_run) VALUES(?,?,?)",[$company,$provider,PHP_INT_MAX]);
        foreach(self::jobs($provider) as $job){
            $queue->enqueue($company,$job);
            // Preserve active jobs and provider retry windows on repeated starts.
            $this->db->run("UPDATE jobs SET state='pending',attempts=0,error=NULL,next_run=? WHERE company_id=? AND provider=? AND state='blocked' AND lease_token IS NULL",[
                time(),$company,$job,
            ]);
        }
        return ['message'=>'Sipariş ve stok okuma görevleri sıraya alındı.','transfer'=>$this->status($company,$provider)];
    }

    public function setupNotice(int $company,string $provider):?string
    {
        $record=$this->store->read($company,$provider);
        $config=$record['fields']??[];
        if(!isset($config[DirectMarketplaceConnections::PROVIDERS[$provider]['fields'][0][0]]))return null;
        return $this->unavailable($company,$provider,$config)[1]??null;
    }

    public function status(int $company,string $provider): array
    {
        $result=[];
        foreach(self::jobs($provider) as $type=>$job){
            $row=$this->db->one('SELECT state,next_run,attempts,error FROM jobs WHERE company_id=? AND provider=?',[$company,$job]);
            $snapshot=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[DirectMarketplaceSyncAdapter::stateKey($company,$provider,$type)]);
            $progress=$row&&$snapshot?json_decode($snapshot['preference_value'],true,64,JSON_THROW_ON_ERROR):[];
            $completed=$progress['lastCompletedAt']??null;
            $result[$type]=['state'=>$row['state']??'idle','error'=>$row['error']??null,'lastSuccessAt'=>$completed,
                'attempts'=>(int)($row['attempts']??0),'partial'=>isset($progress['page'])];
        }
        return $result;
    }
}

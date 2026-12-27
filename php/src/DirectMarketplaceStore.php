<?php
declare(strict_types=1);
namespace Omnigo;

/** Store-specific encrypted settings use the existing application preference store. */
final class DirectMarketplaceStore
{
    private IntegrationVault $legacy;
    private DeliveryCipher $cipher;

    public function __construct(private Database $db,?string $keyPath=null,private ?\Closure $beforeSave=null)
    {
        $keyPath??=dirname(__DIR__).'/storage/backup.key';
        $this->legacy=new IntegrationVault($db,$keyPath);
        $this->cipher=new DeliveryCipher($keyPath);
    }

    private function key(int $company,string $provider): string
    {
        if($provider==='shopify' && !ShopifyStoreScope::available($this->db,$company))Http::fail(404,'Mağaza bulunamadı.');
        if($provider==='teknosa' && (new UpcomingPayoutStore($this->db))->fiesta()!==$company)Http::fail(404,'Pazaryeri bulunamadı.');
        if(!DirectMarketplaceConnections::definition($provider))throw new \InvalidArgumentException('Pazaryeri geçersiz.');
        return 'direct_marketplace:'.$company.':'.$provider;
    }

    public function version(int $company,string $provider):?int
    {
        $row=$this->db->one('SELECT version FROM application_preferences WHERE preference_key=?',[$this->key($company,$provider)])
            ??$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        return $row?(int)$row['version']:null;
    }

    public function read(int $company,string $provider): ?array
    {
        $key=$this->key($company,$provider);
        $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?',[$key]);
        if($row)return ['stored'=>true,'version'=>(int)$row['version'],'fields'=>$this->cipher->open($company,$key,$row['preference_value'])];
        if($provider==='teknosa')return null;
        $record=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        if(!$record)return null;
        return ['stored'=>false,'version'=>(int)$record['version'],'fields'=>$this->legacy->get($company,$provider)??[]];
    }

    public function save(int $company,string $provider,int $expected,array $fields,array $actor,string $auditAction,?bool $adding=null,?string $policy=null,?\Closure $afterSave=null): array
    {
        $key=$this->key($company,$provider);
        return TransactionRetry::run($this->db,function()use($company,$provider,$expected,$fields,$actor,$auditAction,$adding,$policy,$key,$afterSave){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))Http::fail(404,'Mağaza bulunamadı.');
            $previous=$this->read($company,$provider);
            if($this->beforeSave)($this->beforeSave)($company,$provider);
            $selected=$previous!==null&&empty($previous['fields']['removed']);
            if(($previous['version']??0)!==$expected||($adding!==null&&$adding===$selected)||($policy!==null&&!$selected)){
                Http::fail(409,'Mağaza bağlantısı başka bir oturumda değişti. Listeye dönüp güncel kartı yeniden açın.');
            }
            $prior=$selected?$previous['fields']:[];
            $fields=match($policy){
                'hide','show'=>[...$prior,'hidden'=>$policy==='hide'],
                'disconnect'=>array_intersect_key($prior,['storeName'=>true,'hidden'=>true]),
                'delete'=>['removed'=>true],
                default=>[...$prior,...$fields],
            };
            if($provider==='shopify' && isset($fields['shopDomain']))ShopifyStoreScope::bind($this->db,$company,$fields['shopDomain']);
            $payload=$this->cipher->seal($company,$key,$fields);
            $version=$expected+1;
            if(!empty($previous['stored'])){
                $this->db->run('UPDATE application_preferences SET preference_value=?,version=?,updated=? WHERE preference_key=?',[$payload,$version,time(),$key]);
            }else{
                $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,?,?)',[$key,$payload,$version,time()]);
            }
            if($policy==='disconnect'||$policy==='delete'){
                $this->db->run('DELETE FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
                foreach(DirectMarketplaceTransfers::allJobs($provider) as $job){
                    $this->db->run('DELETE FROM jobs WHERE company_id=? AND provider=?',[$company,$job]);
                }
                if(IntegrationImportSchema::tableAvailable($this->db,'inventory_catalog_jobs','company_id')){
                    $this->db->run('DELETE FROM inventory_catalog_jobs WHERE company_id=? AND provider=?',[$company,$provider]);
                }
            }
            $this->db->run('INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,?,?,?)',[
                $actor['id'],$company,$auditAction,json_encode(['provider'=>$provider,'version'=>$version],JSON_THROW_ON_ERROR),gmdate('c'),
            ]);
            return ['version'=>$version,'fields'=>$fields,...($afterSave?$afterSave($fields):[])];
        });
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class UpcomingPayoutSourceRoute
{
    public function __construct(private Database $db) {}

    public function handle(string $method,array $user): never
    {
        Security::admin($user);
        if (!PazaramaCommissionStore::available($this->db)) Http::fail(503,'Hakediş aktarımı şu anda kullanılamıyor.');
        $store = new UpcomingPayoutStore($this->db);
        $company = $store->pilot();
        $source = new UpcomingPayoutSource($this->db,new IntegrationVault($this->db,dirname(__DIR__).'/storage/backup.key'));
        $stores=[];
        foreach(InventoryWorkflow::companies($this->db) as $id){
            $stores[$store->fiesta()===$id?'fiesta':'terzioglu']=$id;
        }
        if ($method === 'GET') {
            $storeSources=array_map(fn(int $id)=>$source->configured($id),$stores);
            Http::json(['sources'=>(object)($company === null ? [] : $source->configured($company)),
                'fiestaPtt'=>$storeSources['fiesta']['pttavm']??null,'storeSources'=>(object)$storeSources]);
        }
        if ($method !== 'POST') Http::fail(405,'İşlem desteklenmiyor.');
        $data = Http::body(24000);
        $provider = Validation::choice($data['provider'] ?? null,array_keys(UpcomingPayoutSource::PANEL_CHANNELS));
        if(array_key_exists('store',$data)){
            $storeKey=$data['store'];
            if(!is_string($storeKey)||!isset($stores[$storeKey])||!in_array($provider,['pttavm','idefix'],true))
                Http::fail(403,'Pazaryeri mağaza kapsamı doğrulanamadı.');
            $company=$stores[$storeKey];
        }
        if ($company === null) Http::fail(404,'Hakediş mağazası bulunamadı.');
        $identity = Validation::text($data['identity'] ?? null,'Satıcı kimliği',80);
        $connection = Validation::text($data['connection'] ?? null,'Pazaryeri bağlantısı',50);
        if (!is_int($data['observedAt'] ?? null) || !is_array($data['rows'] ?? null)) {
            Http::fail(400,'Okuma zamanı veya hakediş kayıtları geçersiz.');
        }
        Http::json($source->receive($company,$provider,$identity,$connection,$data['rows'],$data['observedAt']));
    }
}

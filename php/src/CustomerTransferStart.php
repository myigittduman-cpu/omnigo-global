<?php
declare(strict_types=1);
namespace Omnigo;

/** Each connection is saved and queued using its existing transactional setup. */
final class CustomerTransferStart
{
    public function __construct(private Database $db,private string $keyPath) {}

    public function request(array $actor,int $company,array $input,bool $initialOnly=false): array
    {
        Security::admin($actor);
        $startedAt=time();
        $profileVersion=$input['profileVersion']??null;
        $credentials=$input['connections']??null;
        if($credentials instanceof \stdClass)$credentials=(array)$credentials;
        if(!is_int($profileVersion)||$profileVersion<0||!is_array($credentials)
            ||array_diff_key($credentials,CustomerMarketplaces::PROVIDERS+DirectMarketplaceTransfers::LABELS)){
            Http::fail(400,'Aktarım için müşteri ayarlarını ve API bilgilerini kontrol edin.');
        }
        $this->assertProfile($company,$profileVersion);
        $markets=array_column((new CustomerMarketplaces($this->db))->listing($company),null,'provider');
        $store=new DirectMarketplaceStore($this->db,$this->keyPath,fn(int $scope)=>$this->assertProfile($scope,$profileVersion));
        $direct=new DirectMarketplaceConnections($this->db,$store);
        $extra=array_column($direct->listing($company),null,'provider');
        foreach($credentials as $provider=>$entry){
            if($entry instanceof \stdClass)$credentials[$provider]=$entry=(array)$entry;
            if(!is_array($entry)||!is_int($entry['marketVersion']??null)||!is_int($entry['version']??null)){
                Http::fail(400,'API formunu kontrol edin.');
            }
            $market=$markets[$provider]??$extra[$provider]??null;
            if(!$market||($initialOnly&&$market['configured'])||($market['hidden']&&isset($extra[$provider]))){
                Http::fail(409,'Bağlantıyı Pazaryeri ayarlarından kontrol edin.');
            }
            $this->assertMarket($market,$entry['marketVersion']);
            if(isset($extra[$provider])){
                if($market['version']!==$entry['version'])Http::fail(409,'Bağlantı bilgileri değişti. Kartı yenileyin.');
                DirectMarketplaceConnections::validate($provider,$entry);
                if($provider==='amazontr'&&empty($entry['sellerId']))Http::fail(400,'Amazon Satıcı Kimliği gereklidir.');
                if($provider==='ciceksepeti'&&($entry['environment']??null)!=='production')Http::fail(400,'Çiçeksepeti için canlı API ortamını seçin.');
            }
        }

        $results=[];
        foreach($markets as $provider=>$market){
            if(!$market['selected'])continue;
            try{
                $entry=$credentials[$provider]??null;
                $results[$provider]=$entry===null
                    ?$this->ensure($company,$market,$profileVersion)
                    :$this->save($company,$provider,$entry,(int)$actor['id'],$profileVersion,$initialOnly);
            }catch(HttpError $error){
                $results[$provider]=['state'=>'error','message'=>$error->getMessage()];
            }catch(\Throwable $error){
                error_log('Omnigo aktarım başlangıcı '.$provider.': '.get_class($error));
                $results[$provider]=['state'=>'error','message'=>'Aktarım sıraya alınamadı. Durumu yenileyip tekrar deneyin.'];
            }
        }
        $eligible=array_filter($results,static fn(array $row):bool=>in_array($row['state'],['scheduled','active'],true));
        $inventory='waiting_connections';$inventoryError='';
        if($eligible&&count($eligible)===count($results)){
            try{$inventory=(new InventoryActivationRequest($this->db))->request($company,(int)$actor['id'],$profileVersion,array_keys($eligible));}
            catch(HttpError $error){$inventory='error';$inventoryError=$error->getMessage();}
            catch(\Throwable $error){
                error_log('Omnigo stok başlangıcı: '.get_class($error));
                $inventory='error';$inventoryError='Stok aktarımı sıraya alınamadı. Son kontrolü yenileyin.';
            }
        }
        foreach($extra as $provider=>$market){
            if(!$market['selected']||$market['hidden'])continue;
            try{
                $this->assertProfile($company,$profileVersion);
                $entry=$credentials[$provider]??null;
                if(!$entry&&!$market['configured']){
                    $results[$provider]=['state'=>'waiting','message'=>'API bilgileri bekleniyor.'];continue;
                }
                $transfer=new DirectMarketplaceTransfers($this->db,$store);
                $saved=$entry?$direct->saveAndSchedule($company,$provider,$entry,$actor)
                    :$this->ensureDirect($company,$market,$actor,$transfer);
                $state=$saved['transfer']['orders']['state']??'idle';
                $results[$provider]=['state'=>match($state){
                    'pending','running'=>$entry?'scheduled':'active','idle'=>'waiting',default=>'error',
                },'message'=>$saved['message'],'version'=>$saved['version']??$market['version']];
            }catch(HttpError $error){
                $results[$provider]=['state'=>'error','message'=>$error->getMessage()];
            }catch(\Throwable $error){
                error_log('Omnigo direct setup '.$provider.': '.get_class($error));
                $results[$provider]=['state'=>'error','message'=>'Bağlantı kontrolü başlatılamadı. Pazaryeri ayarlarını kontrol edin.'];
            }
        }
        if($results&&!array_intersect_key($results,CustomerMarketplaces::PROVIDERS)){
            $profile=CustomerSetupSelection::profile($this->db,$company);
            $catalog=array_filter(array_keys($results),DirectMarketplaceTransfers::readsCatalog(...));
            if(!$catalog||!in_array('inventory',$profile['setupOptions']['live']??[],true))$inventory='disabled';
            elseif(($profile['workspacePolicy']['inventory']['mode']??null)==='store')$inventory='manual';
            elseif(!array_diff(array_column($results,'state'),['scheduled','active']))$inventory='scheduled';
        }
        $setupRun=StoreSetupRun::begin($this->db,$company,$profileVersion,$results,$startedAt,$this->keyPath,(int)$actor['id'],$inventoryError!=='');
        return ['companyId'=>$company,'markets'=>(object)$results,'inventory'=>$inventory,'inventoryError'=>$inventoryError,'setupRun'=>$setupRun];
    }

    private function ensureDirect(int $company,array $market,array $actor,DirectMarketplaceTransfers $transfer):array
    {
        $provider=$market['provider'];
        $stages=$transfer->status($company,$provider);
        foreach($stages as $stage){
            if(in_array($stage['state'],['blocked','failed'],true))Http::fail(409,'Bağlantı kontrolünden son hatayı inceleyin.');
        }
        foreach(DirectMarketplaceTransfers::allJobs($provider) as $type=>$job){
            if($stages[$type]['state']==='idle'&&CustomerSetupSelection::jobEnabled($this->db,$company,$job)){
                return $transfer->start($company,$provider,$market['version'],$actor);
            }
        }
        return ['message'=>'Mevcut aktarım görevleri korunuyor.','transfer'=>$stages];
    }

    private function assertMarket(array $market,int $version): void
    {
        if(!$market['selected']||$market['version']!==$version||trim($market['storeName'])===''){
            Http::fail(409,'Mağaza adı veya seçimi değişti. Mağaza bilgilerini yenileyin.');
        }
    }

    private function assertProfile(int $company,int $version): void
    {
        $stored=$this->db->one('SELECT version FROM company_profiles WHERE company_id=?',[$company]);
        if((int)($stored['version']??0)!==$version)Http::fail(409,'Müşteri ayarları değişti. Son kontrolü yenileyin.');
    }

    private function save(int $company,string $provider,array $entry,int $actor,int $version,bool $initialOnly): array
    {
        $vault=new IntegrationVault($this->db,$this->keyPath,function(int $scope,string $key)use($entry,$version,$initialOnly):void{
            $this->assertProfile($scope,$version);
            $markets=array_column((new CustomerMarketplaces($this->db))->listing($scope),null,'provider');
            if($initialOnly&&$markets[$key]['configured'])Http::fail(409,'Kayıtlı API bilgilerini Pazaryeri ayarlarından değiştirin.');
            $this->assertMarket($markets[$key],$entry['marketVersion']);
        });
        match($provider){
            'hepsiburada'=>(new HepsiburadaConnection($this->db,$vault))->save($company,$entry,$actor),
            'koctas'=>(new KoctasConnection($this->db,$vault))->save($company,$entry,$actor),
            'n11'=>(new N11Connection($this->db,$vault))->save($company,$entry,$actor),
            'pazarama'=>(new PazaramaConnection($this->db,$vault))->save($company,$entry,$actor),
            default=>(new MarketplaceConnection($this->db,$vault,$provider))->save($company,$entry),
        };
        return ['state'=>'scheduled','message'=>'API kaydedildi. İlk bağlantı kontrolü sıraya alındı.'];
    }

    private function ensure(int $company,array $market,int $version): array
    {
        if(!$market['configured'])return ['state'=>'waiting','message'=>'API bilgileri bekleniyor.'];
        return TransactionRetry::run($this->db,function()use($company,$market,$version){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $this->assertProfile($company,$version);
            $current=array_column((new CustomerMarketplaces($this->db))->listing($company),null,'provider')[$market['provider']];
            $this->assertMarket($current,$market['version']);
            $settings=(new IntegrationVault($this->db,$this->keyPath))->get($company,$market['provider']);
            if(empty($settings['enabled']))return ['state'=>'waiting','message'=>'Etkin API bağlantısı bekleniyor.'];
            $job=$this->db->one('SELECT state,next_run FROM jobs WHERE company_id=? AND provider=?',[$company,$market['name']]);
            if(!$job){
                (new SyncQueue($this->db))->enqueue($company,$market['name']);
                return ['state'=>'scheduled','message'=>'Bağlantı kontrolü sıraya alındı.'];
            }
            if(in_array($job['state'],['blocked','failed'],true))
                return ['state'=>'error','message'=>'Son kontrol başarısız. Bağlantı kontrolünden durumu inceleyin.'];
            return ['state'=>'active','message'=>'Aktarım görevleri kayıtlı. Sıradaki kontrol zamanı korunuyor.'];
        });
    }
}

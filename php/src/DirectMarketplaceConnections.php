<?php
declare(strict_types=1);
namespace Omnigo;

/** Store-scoped onboarding for providers whose automatic transfers are not enabled yet. */
final class DirectMarketplaceConnections
{
    public const PROVIDERS = [
        'amazontr'=>['name'=>'Amazon Türkiye','fields'=>[
            ['clientId','LWA uygulama kimliği','text',512],
            ['clientSecret','LWA uygulama gizli anahtarı','password',4096],
            ['refreshToken','Satıcı yetkilendirme yenileme belirteci','password',4096],
            ['sellerId','Amazon Satıcı Kimliği','optional',32],
        ]],
        'ciceksepeti'=>['name'=>'Çiçeksepeti','fields'=>[
            ['sellerId','Satıcı ID','text',32],
            ['apiKey','API anahtarı','password',4096],
            ['environment','API ortamı','select',0],
        ]],
        'mediamarkt'=>['name'=>'MediaMarkt Türkiye','fields'=>[
            ['apiHost','MediaMarkt Mirakl satıcı paneli adresi','url',180],
            ['shopId','Mağaza ID (Shop ID)','text',18],
            ['apiKey','API anahtarı','password',4096],
        ]],
    ];

    public const SHOPIFY = ['name'=>'Shopify','fields'=>[
        ['shopDomain','Kalıcı mağaza adresi (*.myshopify.com)','text',100],
        ['clientId','Uygulama Client ID','text',128],
        ['clientSecret','Uygulama Client secret','password',512],
        ['locationId','Shopify stok konumu ID','text',20],
    ]];

    public const TEKNOSA = ['name'=>'Teknosa','fields'=>[
        ['shopId','Mağaza ID (Shop ID)','text',18],
        ['apiKey','API anahtarı','password',4096],
    ]];

    public static function definition(string $provider): ?array
    {
        if($provider==='shopify')return self::SHOPIFY;
        return $provider==='teknosa' ? self::TEKNOSA : (self::PROVIDERS[$provider]??null);
    }

    private DirectMarketplaceStore $store;

    public function __construct(private Database $db,?DirectMarketplaceStore $store=null,private ?DirectMarketplaceReadClient $readClient=null)
    {
        $this->store=$store??new DirectMarketplaceStore($db);
    }

    public function listing(int $company): array
    {
        $items=[];
        $providers=self::PROVIDERS;
        if((new UpcomingPayoutStore($this->db))->fiesta()===$company)$providers['teknosa']=self::TEKNOSA;
        if(ShopifyStoreScope::available($this->db,$company))$providers['shopify']=self::SHOPIFY;
        foreach($providers as $provider=>$definition){
            $items[]=['provider'=>$provider,...$definition,...$this->status($company,$provider)];
        }
        return $items;
    }

    public function status(int $company,string $provider): array
    {
        return self::publicStatus($provider,$this->store->read($company,$provider));
    }

    private static function publicStatus(string $provider,?array $record): array
    {
        $config=$record['fields']??[];
        $status=['selected'=>$record!==null&&empty($config['removed']),'configured'=>isset($config[self::definition($provider)['fields'][0][0]]),
            'storeName'=>$config['storeName']??'','version'=>(int)($record['version']??0),'hidden'=>!empty($config['hidden'])];
        if($provider==='amazontr'){
            $status['storedFieldNames']=array_values(array_filter(array_column(self::definition($provider)['fields'],0),
                static fn(string $name):bool=>is_string($config[$name]??null)&&trim($config[$name])!==''));
        }
        return $status;
    }

    public function saveStore(int $company,string $provider,array $input,array $actor): array
    {
        Security::admin($actor);
        $storeName=Validation::text($input['storeName']??null,'Mağaza adı',150);
        $saved=$this->store->save($company,$provider,self::expectedVersion($input),['storeName'=>$storeName],
            $actor,self::definition($provider)['name'].' mağaza adı kaydedildi',($input['action']??null)==='add');
        return self::publicStatus($provider,$saved)+['message'=>'Mağaza adı kaydedildi.'];
    }

    public function save(int $company,string $provider,array $input,array $actor): array
    {
        Security::admin($actor);
        $expected=self::expectedVersion($input);
        $fields=$this->credentialsForSave($company,$provider,$input,$expected);
        $saved=$this->store->save($company,$provider,$expected,$fields,
            $actor,self::definition($provider)['name'].' API bilgileri kaydedildi');
        return self::publicStatus($provider,$saved)+['message'=>'API bilgileri şifreli olarak kaydedildi.'];
    }

    public function saveAndSchedule(int $company,string $provider,array $input,array $actor):array
    {
        Security::admin($actor);
        $expected=self::expectedVersion($input);
        $fields=$this->credentialsForSave($company,$provider,$input,$expected);
        $transfer=new DirectMarketplaceTransfers($this->db,$this->store);
        $saved=$this->store->save($company,$provider,$expected,$fields,
            $actor,self::definition($provider)['name'].' API bilgileri kaydedildi',adding:false,
            afterSave:fn(array $config):array=>$transfer->afterCredentialsSaved($company,$provider,$config));
        return self::publicStatus($provider,$saved)+['message'=>$saved['message'],'transfer'=>$saved['transfer']];
    }

    public function changeVisibilityOrConnection(int $company,string $provider,array $input,array $actor): array
    {
        Security::admin($actor);
        $action=$input['action']??null;
        $labels=['show'=>'kartı gösterildi','hide'=>'kartı gizlendi','disconnect'=>'bağlantısı kaldırıldı','delete'=>'mağaza tanımı silindi'];
        if(!is_string($action)||!isset($labels[$action]))Http::fail(400,'Mağaza işlemi geçersiz.');
        $message=self::definition($provider)['name'].' '.$labels[$action];
        $saved=$this->store->save($company,$provider,self::expectedVersion($input),[],$actor,$message,policy:$action);
        return self::publicStatus($provider,$saved)+['message'=>$message.'.'];
    }

    private function credentialsForSave(int $company,string $provider,array $input,int $expected):array
    {
        if($provider==='shopify'){
            $this->store->version($company,$provider);
            $fields=self::validate($provider,$input);
            try{
                $reader=($this->readClient??new DirectMarketplaceReadClient())->shopify($fields,time()+25);
            }catch(SyncFailure $error){
                Http::fail(422,'Shopify erişim belirteci alınamadı (HTTP '.$error->httpStatus.').');
            }
            try{
                $verified=$reader->verify();
            }catch(SyncFailure $error){
                Http::fail(422,'Shopify konum, sipariş ve ürün okuma sorgusu başarısız ('.$error->httpStatus.').');
            }
            if(!$verified)Http::fail(422,'Shopify stok konumu doğrulanamadı.');
            return $fields;
        }
        if($provider!=='amazontr')return self::validate($provider,$input);

        $record=$this->store->read($company,$provider);
        if(($record['version']??0)!==$expected)Http::fail(409,'Bağlantı bilgileri değişti. Kartı yeniden açın.');
        $prior=$record['fields']??[];
        if(empty($prior['removed'])&&isset($prior['clientId'])){
            $hasUpdate=false;
            foreach(self::definition($provider)['fields'] as [$name]){
                $value=$input[$name]??'';
                if(is_string($value)&&trim($value)===''){
                    $input[$name]=$prior[$name]??'';
                }else{
                    $hasUpdate=true;
                }
            }
            if(!$hasUpdate)Http::fail(400,'Güncellemek istediğiniz en az bir alanı doldurun.');
        }
        return self::validate($provider,$input);
    }

    private static function expectedVersion(array $input): int
    {
        $expected=$input['version']??null;
        if(!is_int($expected)||$expected<0)Http::fail(400,'Bağlantı sürümü geçersiz.');
        return $expected;
    }

    public function verify(int $company,string $provider): array
    {
        $record=$this->store->read($company,$provider);
        $version=$record['version']??0;
        $credentials=$record['fields']??[];
        if(!isset($credentials[self::definition($provider)['fields'][0][0]]))Http::fail(409,'Önce bağlantı bilgilerini kaydedin.');
        (new DirectMarketplaceProbe())->verify($provider,$credentials);
        if($this->status($company,$provider)['version']!==$version)Http::fail(409,'Bağlantı bilgileri değişti. Kontrolü yeniden yapın.');
        return ['message'=>'API erişimi doğrulandı.'];
    }

    public static function validate(string $provider,array $input): array
    {
        $fields=[];
        foreach(self::definition($provider)['fields'] as [$name,$label,$type,$max]){
            $value=$input[$name]??null;
            if($type==='optional'){
                if($value===null||$value==='')continue;
                if(!is_string($value)||!preg_match('/^[A-Z0-9]{5,32}$/D',trim($value)))Http::fail(400,$label.' alanını kontrol edin.');
                $fields[$name]=trim($value);
                continue;
            }
            if($type==='select'){
                if(!in_array($value,['sandbox','production'],true))Http::fail(400,'API ortamını seçin.');
                $fields[$name]=$value;
                continue;
            }
            if(!is_string($value)||!preg_match('/^[\x21-\x7e]{1,'.$max.'}$/D',trim($value)))Http::fail(400,$label.' alanını kontrol edin.');
            $fields[$name]=trim($value);
        }
        if($provider==='shopify'){
            $fields['shopDomain']=strtolower($fields['shopDomain']);
            if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.myshopify\.com$/D',$fields['shopDomain'])
                ||!preg_match('/^[1-9][0-9]{0,19}$/D',$fields['locationId']))
                Http::fail(400,'Shopify mağaza adresini ve stok konumu numarasını kontrol edin.');
        }
        foreach(['shopId','sellerId'] as $id){
            if($provider!=='amazontr'&&isset($fields[$id])&&!preg_match('/^[1-9][0-9]*$/D',$fields[$id]))Http::fail(400,'Satıcı veya mağaza numarasını kontrol edin.');
        }
        if($provider==='mediamarkt'){
            $address=$fields['apiHost'];
            if(!preg_match('#^(?:https://)?(mediamarkt[a-z0-9-]*\.mirakl\.net)(?:/login|/)?$#iD',$address,$match)){
                Http::fail(400,'MediaMarkt tarafından verilen Mirakl panel adresini girin.');
            }
            $fields['apiHost']='https://'.strtolower($match[1]);
        }
        return $fields;
    }
}

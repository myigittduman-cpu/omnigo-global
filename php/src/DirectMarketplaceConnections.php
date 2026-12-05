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

    private IntegrationVault $vault;

    public function __construct(private Database $db,?IntegrationVault $vault=null)
    {
        $this->vault=$vault??new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
    }

    public function listing(int $company): array
    {
        $items=[];
        foreach(self::PROVIDERS as $provider=>$definition){
            $items[]=['provider'=>$provider,...$definition,...$this->status($company,$provider)];
        }
        return $items;
    }

    public function status(int $company,string $provider): array
    {
        $record=$this->db->one('SELECT version FROM records WHERE company_id=? AND kind=?',[$company,'integration_'.$provider]);
        $config=$record?$this->vault->get($company,$provider):[];
        return ['selected'=>$record!==null,'configured'=>isset($config[self::PROVIDERS[$provider]['fields'][0][0]]),
            'storeName'=>$config['storeName']??'','version'=>(int)($record['version']??0)];
    }

    public function saveStore(int $company,string $provider,array $input,array $actor): array
    {
        Security::admin($actor);
        $storeName=Validation::text($input['storeName']??null,'Mağaza adı',150);
        $current=$this->vault->get($company,$provider);
        if(($input['action']==='add')!==($current===null))Http::fail(409,'Mağaza tanımı değişti. Ekranı yeniden açın.');
        $this->write($company,$provider,$input,[...($current??[]),'storeName'=>$storeName],$actor,'mağaza adı kaydedildi');
        return $this->status($company,$provider)+['message'=>'Mağaza adı kaydedildi.'];
    }

    public function save(int $company,string $provider,array $input,array $actor): array
    {
        Security::admin($actor);
        $fields=self::validate($provider,$input);
        $current=$this->vault->get($company,$provider)??[];
        $this->write($company,$provider,$input,[...$current,...$fields],$actor,'API bilgileri kaydedildi');
        return $this->status($company,$provider)+['message'=>'API bilgileri şifreli olarak kaydedildi.'];
    }

    private function write(int $company,string $provider,array $input,array $fields,array $actor,string $auditMessage): void
    {
        $expected=$input['version']??null;
        if(!is_int($expected)||$expected<0)Http::fail(400,'Bağlantı sürümü geçersiz.');
        MarketplaceConnectionSchema::installDirectConnections($this->db);
        $this->vault->save($company,$fields,$provider,function(?array $previous)use($expected,$actor,$company,$provider,$auditMessage){
            if((int)($previous['version']??0)!==$expected)Http::fail(409,'Bağlantı bilgileri değişti. Ekranı yeniden açın.');
            $recordId=(int)($previous['id']??$this->db->insertId());
            (new CustomerManagement($this->db))->audit($actor,$company,self::PROVIDERS[$provider]['name'].' '.$auditMessage,$recordId);
        });
    }

    public function verify(int $company,string $provider): array
    {
        $version=$this->status($company,$provider)['version'];
        $credentials=$this->vault->get($company,$provider);
        if(!isset($credentials[self::PROVIDERS[$provider]['fields'][0][0]]))Http::fail(409,'Önce bağlantı bilgilerini kaydedin.');
        (new DirectMarketplaceProbe())->verify($provider,$credentials);
        if($this->status($company,$provider)['version']!==$version)Http::fail(409,'Bağlantı bilgileri değişti. Kontrolü yeniden yapın.');
        return ['message'=>'API erişimi doğrulandı.'];
    }

    public static function validate(string $provider,array $input): array
    {
        $fields=[];
        foreach(self::PROVIDERS[$provider]['fields'] as [$name,$label,$type,$max]){
            $value=$input[$name]??null;
            if($type==='select'){
                if(!in_array($value,['sandbox','production'],true))Http::fail(400,'API ortamını seçin.');
                $fields[$name]=$value;
                continue;
            }
            if(!is_string($value)||!preg_match('/^[\x21-\x7e]{1,'.$max.'}$/D',trim($value)))Http::fail(400,$label.' alanını kontrol edin.');
            $fields[$name]=trim($value);
        }
        foreach(['shopId','sellerId'] as $id){
            if(isset($fields[$id])&&!preg_match('/^[1-9][0-9]*$/D',$fields[$id]))Http::fail(400,'Satıcı veya mağaza numarasını kontrol edin.');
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

<?php
declare(strict_types=1);
namespace Omnigo;

final class CommerceConnections
{
    public const FIELDS=['paytr'=>['merchantId','merchantKey','merchantSalt'],'iyzico'=>['apiKey','secretKey'],'parasut'=>['clientId','clientSecret','companyId']];
    public function __construct(private Database $db,private DeliveryCipher $cipher){}
    public static function provider(string $provider):void{if(!isset(self::FIELDS[$provider]))Http::fail(400,'Bağlantı sağlayıcısı geçersiz.');}
    public function read(int $company,string $provider):?array
    {
        self::provider($provider);$r=$this->db->one('SELECT * FROM commerce_connections WHERE company_id=? AND provider=?',[$company,$provider]);
        return $r?['version'=>(int)$r['version'],'configuration'=>$this->cipher->open($company,'commerce:'.$provider,$r['payload'])]:null;
    }
    public function summary(int $company,string $provider):array
    {
        $r=$this->read($company,$provider);$c=$r['configuration']??[];
        return ['provider'=>$provider,'version'=>$r['version']??0,'configured'=>$r!==null,'mode'=>'test','liveEnabled'=>false,'authorized'=>$provider==='parasut'&&!empty($c['accessToken'])&&($c['refreshExpiresAt']??0)>time(),
            'message'=>$r?'Test bağlantısı kaydedildi; sağlayıcı hesabıyla uçtan uca doğrulama gerekiyor.':'Başvuru ve test hesabı bekleniyor.'];
    }
    public function save(int $company,string $provider,array $input,array $actor):array
    {
        Security::admin($actor);self::provider($provider);
        if(($input['mode']??'test')!=='test')Http::fail(409,'Canlı işlemler bu geliştirme sürümünde kapalı.');
        return TransactionRetry::run($this->db,function()use($company,$provider,$input,$actor){
            if(!$this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]))Http::fail(404,'Mağaza bulunamadı.');
            $old=$this->read($company,$provider);if(($input['version']??null)!==($old['version']??0))Http::fail(409,'Bağlantı başka bir oturumda değişti.');
            $c=['mode'=>'test'];foreach(self::FIELDS[$provider] as $field){$value=$input[$field]??'';if($value==='')$value=$old['configuration'][$field]??'';
                if(!is_string($value)||strlen($value)<1||strlen($value)>512||preg_match('/[\x00-\x20\x7f]/',$value))Http::fail(400,'Bağlantı alanlarını kontrol edin.');$c[$field]=$value;}
            if($provider==='paytr'&&!preg_match('/^[1-9][0-9]{0,19}$/D',$c['merchantId']))Http::fail(400,'PayTR mağaza numarası geçersiz.');
            if($provider==='parasut'&&!preg_match('/^[1-9][0-9]{0,19}$/D',$c['companyId']))Http::fail(400,'Paraşüt firma numarası geçersiz.');
            $version=($old['version']??0)+1;$this->write($company,$provider,$c,$version);
            $this->db->run('INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,?,?,?)',[$actor['id'],$company,'Test ödeme/muhasebe bağlantısı kaydedildi',json_encode(['provider'=>$provider,'version'=>$version,'mode'=>'test']),gmdate('c')]);
            return $this->summary($company,$provider);
        });
    }
    public function write(int $company,string $provider,array $config,int $version):void
    {
        self::provider($provider);$payload=$this->cipher->seal($company,'commerce:'.$provider,$config);
        if($this->db->one('SELECT company_id FROM commerce_connections WHERE company_id=? AND provider=?',[$company,$provider]))$this->db->run('UPDATE commerce_connections SET payload=?,version=?,updated=? WHERE company_id=? AND provider=?',[$payload,$version,time(),$company,$provider]);
        else $this->db->run('INSERT INTO commerce_connections(company_id,provider,payload,version,updated) VALUES(?,?,?,?,?)',[$company,$provider,$payload,$version,time()]);
    }
}

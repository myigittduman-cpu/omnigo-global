<?php
declare(strict_types=1);
namespace Omnigo;

/** A single OAuth connection check. Credentials are encrypted until the callback is consumed. */
final class ParasutConnectionCheck
{
    public function __construct(private Database $db, private DeliveryCipher $cipher, private CommerceTransport $http){}

    public function start(int $company, array $user, string $mode, string $origin, array $input): array
    {
        $key=self::key($company,$mode);
        $session=self::session($user);
        $fields=['mode'=>$mode];
        foreach(['clientId'=>'İstemci kimliği','clientSecret'=>'İstemci gizli anahtarı','companyId'=>'Paraşüt firma numarası'] as $name=>$label){
            $value=$input[$name]??null;
            if(!is_string($value)||!preg_match('/^[\x21-\x7e]{1,512}$/D',$value))Http::fail(400,$label.' alanını kontrol edin.');
            $fields[$name]=$value;
        }
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$fields['companyId']))Http::fail(400,'Paraşüt firma numarasını kontrol edin.');
        if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~Di',$origin))Http::fail(503,'Paraşüt dönüş adresi hazır değil.');
        $redirect=$origin.'/parasut-oauth-'.$mode.'.html';
        $state=bin2hex(random_bytes(32));
        $verifier=bin2hex(random_bytes(32));
        $payload=$this->cipher->seal($company,$key,[
            'configuration'=>$fields,'state'=>hash('sha256',$state),'session'=>$session,
            'verifier'=>$verifier,'redirect'=>$redirect,'expires'=>time()+600,
        ]);
        TransactionRetry::run($this->db,function()use($company,$key,$payload){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
            $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$payload,time()]);
        });
        return ['url'=>ParasutGateway::authorization($fields,$redirect,$state,$verifier)];
    }

    public function complete(int $company, array $user, string $mode, array $input): array
    {
        $key=self::key($company,$mode);
        $session=self::session($user);
        $state=$input['state']??null;
        $code=$input['code']??null;
        if(!is_string($state)||!preg_match('/^[a-f0-9]{64}$/D',$state)||
            !is_string($code)||!preg_match('/^[\x21-\x7e]{1,4096}$/D',$code)){
            Http::fail(400,'Paraşüt yetkilendirmesi geçersiz.');
        }
        $pending=TransactionRetry::run($this->db,function()use($company,$key,$session,$state){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $record=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
            if(!$record)return null;
            $pending=$this->cipher->open($company,$key,$record['preference_value']);
            if($pending['expires']<time()){
                $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
                return null;
            }
            if(!hash_equals($pending['session'],$session)||!hash_equals($pending['state'],hash('sha256',$state)))return null;
            $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
            return $pending;
        });
        if(!$pending)Http::fail(403,'Paraşüt onay oturumu eşleşmiyor veya süresi doldu. Denemeyi yeniden başlatın.');
        $config=$pending['configuration'];
        $gateway=new ParasutGateway($this->http);
        try{
            $tokens=$gateway->token($config,[
                'grant_type'=>'authorization_code','code'=>$code,
                'redirect_uri'=>$pending['redirect'],'code_verifier'=>$pending['verifier'],
            ]);
            $gateway->purchaseAccess($config+$tokens);
        }catch(CommerceFailure $error){
            $status=in_array($error->status,[400,401,403,404,429],true)?$error->status:502;
            Http::fail(in_array($status,[400,401],true)?422:$status,match($status){
                400,401=>'Paraşüt yetkilendirmeyi kabul etmedi. İstemci bilgilerini, ortamı ve dönüş adresini kontrol edin.',
                403,404=>'Paraşüt seçilen firmada alış faturası okuma erişimini doğrulamadı. Firma numarasını ve Paraşüt kullanıcı yetkisini kontrol edin.',
                429=>'Paraşüt istek sınırına ulaşıldı. Daha sonra yeniden deneyin.',
                default=>'Paraşüt doğrulaması tamamlanamadı. Lütfen yeniden deneyin.',
            });
        }
        return ['verified'=>true,'mode'=>$mode,'message'=>'Seçili Paraşüt firmasının alış faturası okuma erişimi doğrulandı.'];
    }

    private static function key(int $company,string $mode): string
    {
        if(!in_array($mode,['live','test'],true))Http::fail(400,'Paraşüt ortamını seçin.');
        return 'parasut_check:'.$company.':'.$mode;
    }

    private static function session(array $user): string
    {
        Security::admin($user);
        $token=$user['token']??null;
        if(!is_string($token)||strlen($token)!==64)Http::fail(401,'Yönetici oturumunu doğrulayın.');
        return hash('sha256',$token);
    }
}

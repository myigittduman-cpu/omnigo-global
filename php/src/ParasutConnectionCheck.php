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
        $persist=($input['saveConnection']??false)===true;
        $sales=($input['salesAccess']??false)===true;
        if($sales&&!$persist)Http::fail(400,'Satış faturaları için canlı bağlantıyı seçin.');
        if($persist)$this->requireFiesta($company,$mode);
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
            'configuration'=>$fields,'saveConnection'=>$persist,'salesAccess'=>$sales,'state'=>hash('sha256',$state),'session'=>$session,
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
        $sales=($pending['salesAccess']??false)===true;
        $gateway=new ParasutGateway($this->http);
        try{
            $tokens=$gateway->token($config,[
                'grant_type'=>'authorization_code','code'=>$code,
                'redirect_uri'=>$pending['redirect'],'code_verifier'=>$pending['verifier'],
            ]);
            if($sales)$gateway->salesAccess($config+$tokens);
            else $gateway->purchaseAccess($config+$tokens);
        }catch(CommerceFailure $error){
            $status=in_array($error->status,[400,401,403,404,429],true)?$error->status:502;
            Http::fail(in_array($status,[400,401],true)?422:$status,match($status){
                400,401=>'Paraşüt yetkilendirmeyi kabul etmedi. İstemci bilgilerini, ortamı ve dönüş adresini kontrol edin.',
                403,404=>$sales?'Satış faturalarına erişilemedi. Firma numarasını ve Paraşüt kullanıcısının Uygulama Entegrasyonları yetkisini kontrol edin.':'Paraşüt seçilen firmada alış faturası okuma erişimini doğrulamadı. Firma numarasını ve Paraşüt kullanıcı yetkisini kontrol edin.',
                429=>'Paraşüt istek sınırına ulaşıldı. Daha sonra yeniden deneyin.',
                default=>'Paraşüt doğrulaması tamamlanamadı. Lütfen yeniden deneyin.',
            });
        }
        if(($pending['saveConnection']??false)===true){
            TransactionRetry::run($this->db,function()use($company,$mode,$config,$tokens){
                $this->requireFiesta($company,$mode,true);
                $key='parasut_live:'.$company;
                $stored=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key]);
                if($stored&&$this->cipher->open($company,$key,$stored['preference_value'])['companyId']!==$config['companyId'])
                    Http::fail(409,'Kayıtlı Paraşüt firması farklı. Firma eşleşmesini kontrol edin.');
                $payload=$this->cipher->seal($company,$key,$config+$tokens);
                if($stored)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$payload,time(),$key]);
                else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$payload,time()]);
            });
            if($sales)return ['verified'=>true,'mode'=>$mode,'message'=>'Fiesta Ankastre bağlandı. Satış faturası okuma yetkisi doğrulandı. Fatura oluşturulmadı.'];
            return ['verified'=>true,'mode'=>$mode,'message'=>'Fiesta Ankastre bağlantısı kaydedildi. Alış faturası okuma yetkisi doğrulandı.'];
        }
        return ['verified'=>true,'mode'=>$mode,'message'=>'Seçili Paraşüt firmasının alış faturası okuma erişimi doğrulandı.'];
    }

    private function liveConfig(int $company,?string $rejectedToken=null):array
    {
        $this->requireFiesta($company,'live');
        $key='parasut_live:'.$company;
        return $this->db->transaction(function()use($company,$key,$rejectedToken){
            $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            if(!$row)Http::fail(409,'Önce Fiesta için canlı Paraşüt bağlantısını kaydedin.');
            $saved=$this->cipher->open($company,$key,$row['preference_value']);
            if(($saved['mode']??null)!=='live')Http::fail(409,'Canlı Paraşüt bağlantısını kontrol edin.');
            if($saved['expiresAt']>time()+60&&$saved['accessToken']!==$rejectedToken)return $saved;
            if($saved['refreshExpiresAt']<=time())Http::fail(409,'Fiesta için Paraşüt yetkisini yenileyin.');
            $tokens=(new ParasutGateway($this->http))->token($saved,['grant_type'=>'refresh_token','refresh_token'=>$saved['refreshToken']]);
            $saved=array_replace($saved,$tokens);
            $this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$this->cipher->seal($company,$key,$saved),time(),$key]);
            return $saved;
        });
    }

    private function liveRead(int $company,\Closure $request):mixed
    {
        try{
            $config=$this->liveConfig($company);
            try{return $request($config);}
            catch(CommerceFailure $failure){
                if($failure->status!==401)throw $failure;
                return $request($this->liveConfig($company,$config['accessToken']));
            }
        }catch(CommerceFailure $failure){
            match($failure->status){
                400,401=>Http::fail(409,'Paraşüt yetkisini Yönetici Portalı’ndan yenileyin.'),
                403=>Http::fail(403,'Paraşüt fatura erişimi reddedildi. Kullanıcı rolünü ve Uygulama Entegrasyonları iznini kontrol edin.'),
                404=>Http::fail(404,'Paraşüt kaydı bağlı firmada bulunamadı.'),
                429=>Http::fail(429,'Paraşüt istek sınırına ulaşıldı. Daha sonra yeniden deneyin.'),
                default=>Http::fail(502,'Paraşüt yanıtı doğrulanamadı. Daha sonra yeniden deneyin.'),
            };
        }
    }
    private function fiestaRead(int $company,\Closure $action):array
    {
        $this->requireFiesta($company,'live');
        try{return $action(FiestaParasutBridge::connect($this->db,$company,$this->http));}
        catch(CommerceFailure $error){
            $status=in_array($error->status,[403,404,409,429],true)?$error->status:(in_array($error->status,[401,422],true)?409:502);
            Http::fail($status,$error->getMessage());
        }
    }

    public function verifySales(int $company):array
    {
        if(FiestaParasutBridge::installed($company)){
            return $this->fiestaRead($company,static function(FiestaParasutBridge $bridge):array{
                $bridge->status();
                $warehouses=$bridge->page('warehouses',1);
                $products=$bridge->page('products',1);
                return ['verified'=>true,'message'=>'Fiesta bağlantısı etkin. Ürün ve depo erişimi doğrulandı. Resmî fatura ve stok gönderimi kapalı.',
                    'warehouseCount'=>$warehouses['total']??null,'productCount'=>$products['total']??null];
            });
        }
        $gateway=new ParasutGateway($this->http);
        $this->liveRead($company,static function(array $config)use($gateway):void{$gateway->salesAccess($config);});
        return ['verified'=>true,'message'=>'Fiesta Ankastre satış faturası erişimi doğrulandı.'];
    }
    public function webInvoice(int $company,string $project,string $order,string $id,int $amount,string $created=''):array
    {
        if(!FiestaWebOrders::matches($company,$project)||!preg_match('/^[a-f0-9]{24}$/D',$order))
            Http::fail(403,'Mağaza veya sipariş doğrulanamadı.');
        if(!preg_match('/^[1-9][0-9]{0,23}$/D',$id))Http::fail(400,'Paraşüt kayıt numarasını kontrol edin.');
        if(FiestaParasutBridge::installed($company)){
            return $this->fiestaRead($company,static fn(FiestaParasutBridge $bridge):array=>$bridge->invoice($order,$id,$created,$amount));
        }
        $gateway=new ParasutGateway($this->http);
        $attrs=$this->liveRead($company,static fn(array $config)=>$gateway->salesInvoice($config,$id));
        if(($attrs['item_type']??null)!=='invoice'||($attrs['archived']??null)!==false||!empty($attrs['cancelled'])
            ||!in_array($attrs['currency']??null,['TRL','TRY'],true)||($attrs['order_no']??null)!=='OG-'.strtoupper($order))
            Http::fail(409,'Aktif TL faturası ve sipariş numarası eşleşmesi doğrulanamadı.');
        $total=$attrs['net_total']??null;
        if(is_float($total)&&is_finite($total))$total=(string)$total;
        if((!is_string($total)&&!is_int($total))||!preg_match('/^[0-9]+(?:\.[0-9]{1,2}0*)?$/D',(string)$total))
            Http::fail(409,'Paraşüt fatura toplamı doğrulanamadı.');
        if(is_string($total)&&str_contains($total,'.'))$total=rtrim(rtrim($total,'0'),'.');
        if(CommerceTransport::cents($total)!==$amount)Http::fail(409,'Paraşüt faturası ve sipariş tutarları eşleşmiyor.');
        return ['document'=>'invoice','reference'=>$attrs['invoice_no']??null,'issued'=>$attrs['issue_date']??null,
            'amountCents'=>$amount,'parasutId'=>$id];
    }
    public function bills(int $company,int $page):array
    {
        $response=$this->liveRead($company,function(array $config)use($page):array{
            $query=http_build_query(['sort'=>'-issue_date','page'=>['number'=>$page,'size'=>25],'include'=>'supplier,details.product']);
            $url='https://api.parasut.com/v4/'.$config['companyId'].'/purchase_bills?'.$query;
            return CommerceTransport::accept($this->http->send('GET',$url,['Authorization: Bearer '.$config['accessToken']]));
        });
        if(!is_array($response['data']??null)||!array_is_list($response['data']))throw new CommerceFailure('Alış faturası listesi okunamadı.');
        $included=[];
        foreach($response['included']??[] as $resource)$included[$resource['type']][$resource['id']]=$resource['attributes']??[];
        $items=[];
        foreach($response['data'] as $bill){
            if(($bill['type']??'')!=='purchase_bills')throw new CommerceFailure('Alış faturası türü doğrulanamadı.');
            $attrs=$bill['attributes'];$supplier=$bill['relationships']['supplier']['data']??[];
            $lines=[];
            foreach($bill['relationships']['details']['data']??[] as $ref){
                $detail=$included[$ref['type']][$ref['id']]??[];
                $lines[]=['id'=>$ref['id'],'description'=>$detail['description']??'','quantity'=>$detail['quantity']??null];
            }
            $items[]=['id'=>$bill['id'],'number'=>$attrs['invoice_no']??'','date'=>$attrs['issue_date']??'','supplier'=>$included[$supplier['type']??''][$supplier['id']??'']['name']??'','lines'=>$lines];
        }
        return ['items'=>$items,'hasNext'=>!empty($response['links']['next'])];
    }

    private function requireFiesta(int $company,string $mode,bool $lock=false):void
    {
        if($company!==4||$mode!=='live')Http::fail(403,'Bu bağlantı yalnız Fiesta Ankastre için kullanılabilir.');
        $row=$this->db->one('SELECT name FROM companies WHERE id=?'.($lock?$this->db->lock():''),[$company]);
        if(($row['name']??null)!=='FIESTA ANKASTRE')Http::fail(403,'Mağaza kimliği doğrulanamadı.');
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

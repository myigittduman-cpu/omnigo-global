<?php
declare(strict_types=1);
namespace Omnigo;

/** Yeni başvurular için Authorization Code + PKCE; kullanıcı şifresi alınmaz. */
final class ParasutGateway
{
    public const ISSUER='https://id-staging.parasut.com/realms/parasut/protocol/openid-connect';
    public const API_BASE='https://api-staging.parasut.com/v4';
    private const LIVE_ISSUER='https://id.parasut.com/realms/parasut/protocol/openid-connect';
    private const LIVE_API_BASE='https://api.parasut.com/v4';
    public function __construct(private CommerceTransport $http){}
    public static function authorization(array $config,string $redirect,string $state,string $verifier):string
    {
        $issuer=self::issuer($config);
        $challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
        return $issuer.'/auth?'.http_build_query(['client_id'=>$config['clientId'],'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid offline_access','state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256','kc_idp_hint'=>'parasut'],'','&',PHP_QUERY_RFC3986);
    }
    public function token(array $config,array $grant):array
    {
        $r=CommerceTransport::accept($this->http->send('POST',self::issuer($config).'/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['client_id'=>$config['clientId'],'client_secret'=>$config['clientSecret'],...$grant],'','&',PHP_QUERY_RFC3986)));
        foreach(['access_token','refresh_token'] as $field)if(!is_string($r[$field]??null)||$r[$field]===''||strlen($r[$field])>16384||preg_match('/[\x00-\x20\x7f]/',$r[$field]))throw new CommerceFailure('Paraşüt yetki yanıtı doğrulanamadı.');
        $lifetime=$r['refresh_expires_in']??null;
        if(!is_string($r['token_type']??null)||strcasecmp($r['token_type'],'Bearer')!==0
            ||!is_int($r['expires_in']??null)||$r['expires_in']<1||!is_int($lifetime)||$lifetime<0)
            throw new CommerceFailure('Paraşüt yetki süresi doğrulanamadı.');
        // Confidential clients receive a rolling 30-day idle window for offline grants.
        $offline=is_string($r['scope']??null)&&in_array('offline_access',explode(' ',$r['scope']),true);
        if($lifetime===0){
            if(!$offline||empty($config['clientSecret']))throw new CommerceFailure('Paraşüt çevrimdışı erişimi doğrulanamadı.');
            $lifetime=30*86400;
        }
        $now=time();
        return ['accessToken'=>$r['access_token'],'refreshToken'=>$r['refresh_token'],
            'expiresAt'=>$now+$r['expires_in'],'refreshExpiresAt'=>$now+$lifetime];
    }
    public function salesAccess(array $config):void
    {
        $data=$this->salesRead($config,'?page%5Bsize%5D=1');
        if(!array_is_list($data)||count($data)>1||($data!==[]&&($data[0]['type']??null)!=='sales_invoices'))
            throw new CommerceFailure('Paraşüt satış faturası yanıtı doğrulanamadı.');
    }
    public function salesInvoice(array $config,string $id):array
    {
        if(!preg_match('/^[1-9][0-9]{0,23}$/D',$id))Http::fail(400,'Paraşüt kayıt numarasını kontrol edin.');
        $data=$this->salesRead($config,'/'.$id);
        if(($data['type']??null)!=='sales_invoices'||($data['id']??null)!==$id||!is_array($data['attributes']??null))
            throw new CommerceFailure('Paraşüt satış faturası doğrulanamadı.');
        return $data['attributes'];
    }
    private function salesRead(array $config,string $suffix):array
    {
        if(($config['mode']??null)!=='live'||!preg_match('/^[1-9][0-9]{0,19}$/D',$config['companyId']??''))
            throw new CommerceFailure('Canlı Paraşüt firması doğrulanamadı.');
        $result=CommerceTransport::accept($this->http->send('GET',
            self::LIVE_API_BASE.'/'.$config['companyId'].'/sales_invoices'.$suffix,
            ['Authorization: Bearer '.$config['accessToken']]));
        if(!is_array($result['data']??null))throw new CommerceFailure('Paraşüt satış faturası yanıtı okunamadı.');
        return $result['data'];
    }
    public function purchaseAccess(array $config): void
    {
        $base=match($config['mode']??null){
            'live'=>self::LIVE_API_BASE,
            'test'=>self::API_BASE,
            default=>throw new CommerceFailure('Paraşüt ortamı geçersiz.'),
        };
        if(!preg_match('/^[1-9][0-9]{0,19}$/D',$config['companyId']))throw new CommerceFailure('Paraşüt firma numarası geçersiz.');
        $data=CommerceTransport::accept($this->http->send('GET',
            $base.'/'.$config['companyId'].'/purchase_bills?page%5Bsize%5D=1',
            ['Authorization: Bearer '.$config['accessToken']]))['data']??null;
        if(!is_array($data)||!array_is_list($data))throw new CommerceFailure('Paraşüt alış faturası yanıtı doğrulanamadı.');
    }
    private static function issuer(array $config): string
    {
        return match($config['mode']??null){
            'live'=>self::LIVE_ISSUER,
            'test'=>self::ISSUER,
            default=>throw new CommerceFailure('Paraşüt ortamı geçersiz.'),
        };
    }
    public function scope(array $config):void
    {
        $r=CommerceTransport::accept($this->http->send('GET',self::API_BASE.'/me?include=companies',['Authorization: Bearer '.$config['accessToken']]));
        $companies=$r['data']['relationships']['companies']['data']??[];
        if(!is_array($companies)||!in_array($config['companyId'],array_map(static fn($c)=>(string)($c['id']??''),$companies),true))throw new CommerceFailure('Paraşüt yetkisi seçilen firmayla eşleşmiyor.');
    }
    public function invoice(array $config,array $document,string $uuid):array
    {
        if(($config['mode']??'')!=='test')throw new CommerceFailure('Paraşüt canlı fatura aktarımı kapalı.');
        $this->scope($config);$base=self::API_BASE.'/'.$config['companyId'].'/sales_invoices';$headers=['Authorization: Bearer '.$config['accessToken'],'Content-Type: application/vnd.api+json'];
        $existing=$this->http->send('GET',$base.'/find_by_external_reference_key?'.http_build_query(['external_reference_key'=>$uuid]),$headers);
        if($existing['status']===200)return $this->invoiceResult($existing['body']);
        if($existing['status']!==404)CommerceTransport::accept($existing);
        $document['data']['relationships']['external_reference_key']=['data'=>['type'=>'external_reference_keys','attributes'=>['key'=>$uuid]]];
        $r=$this->http->send('POST',$base,$headers,CommerceTransport::json($document));
        // Ağ kesilmesi veya eşzamanlı istek sonrasında yalnız aynı UUID ile sorgulanır.
        if($r['status']===422){$found=$this->http->send('GET',$base.'/find_by_external_reference_key?'.http_build_query(['external_reference_key'=>$uuid]),$headers);if($found['status']===200)return $this->invoiceResult($found['body']);}
        return $this->invoiceResult(CommerceTransport::accept($r,[201]));
    }
    private function invoiceResult(array $response):array
    {
        $id=$response['data']['id']??null;if(!is_string($id)||!preg_match('/^[0-9]{1,24}$/D',$id)||($response['data']['type']??'')!=='sales_invoices')throw new CommerceFailure('Paraşüt fatura kaydı doğrulanamadı.');
        return ['remoteId'=>$id,'testMode'=>true,'legalized'=>false,'message'=>'Test satış kaydı oluşturuldu; e-Fatura/e-Arşiv resmileştirmesi yapılmadı.'];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class CommerceTransport
{
    private const HOSTS=['www.paytr.com','sandbox-api.iyzipay.com','api-staging.parasut.com','id-staging.parasut.com'];
    public function __construct(private ?\Closure $transport=null){}
    public function send(string $method,string $url,array $headers=[],?string $body=null):array
    {
        $p=parse_url($url);
        $host=$p['host']??'';
        $path=$p['path']??'';
        $parasutCheck=($host==='id.parasut.com'&&$method==='POST'&&$path==='/realms/parasut/protocol/openid-connect/token')||
            ($host==='api.parasut.com'&&$method==='GET'&&preg_match('~^/v4/[1-9][0-9]{0,19}/(?:purchase_bills|sales_invoices(?:/[1-9][0-9]{0,23})?)$~D',$path));
        if(!$p||($p['scheme']??'')!=='https'||(!in_array($host,self::HOSTS,true)&&!$parasutCheck&&!($method==='POST'&&$url===FiestaParasutBridge::ENDPOINT))||isset($p['user'])||isset($p['pass'])||isset($p['port'])||isset($p['fragment']))throw new CommerceFailure('Sağlayıcı adresi geçersiz.');
        if(!in_array($method,['GET','POST'],true))throw new CommerceFailure('Sağlayıcı işlemi geçersiz.');
        foreach($headers as $header)if(!is_string($header)||strpbrk($header,"\r\n")!==false)throw new CommerceFailure('Sağlayıcı başlığı geçersiz.');
        if($this->transport)return ($this->transport)($method,$url,$headers,$body);
        $bytes='';$retryAfter=0;$ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>['Accept: application/json',...$headers],CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$bytes){if(strlen($bytes)+strlen($chunk)>1048576)return 0;$bytes.=$chunk;return strlen($chunk);},
            CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$retryAfter){if(preg_match('/^Retry-After:\s*(\d+)/i',$line,$m))$retryAfter=min(86400,(int)$m[1]);return strlen($line);}]);
        if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
        try{$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);}
        finally{curl_close($ch);}
        if($ok===false)throw new CommerceFailure('Sağlayıcıya ulaşılamadı; işlem sonucu yeniden kontrol edilecek.',true,30);
        $data=[];if($bytes!==''){try{$data=json_decode($bytes,true,48,JSON_THROW_ON_ERROR);}catch(\JsonException){if($status>=200&&$status<300)throw new CommerceFailure('Sağlayıcı yanıtı doğrulanamadı.',true,30);$data=[];}}
        return ['status'=>$status,'body'=>is_array($data)?$data:[],'retryAfter'=>$retryAfter];
    }
    public static function accept(array $response,array $codes=[200]):array
    {
        if(in_array($response['status'],$codes,true))return $response['body'];
        $status=(int)$response['status'];
        throw new CommerceFailure(match($status){401=>'Bağlantı yetkilendirmesini yenileyin.',403=>'Bu işlem için sağlayıcı yetkisi yok.',429=>'Sağlayıcı istek sınırına ulaşıldı.',default=>'Sağlayıcı işlemi tamamlanamadı.'},$status===429||$status>=500,(int)($response['retryAfter']??0),$status);
    }
    public static function json(array $value):string{return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    public static function money(int $cents):string
    {if($cents<0||$cents>999999999)Http::fail(400,'Tutar geçersiz.');return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);}
    public static function cents(mixed $value):int
    {
        if(is_int($value))$value=(string)$value;
        if(!is_string($value)||!preg_match('/^(0|[1-9][0-9]{0,7})(?:\.([0-9]{1,2}))?$/D',$value,$m))throw new CommerceFailure('Ödeme tutarı doğrulanamadı.');
        return (int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    }
}

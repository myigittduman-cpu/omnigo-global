<?php
declare(strict_types=1);
namespace Omnigo;

/** Distinguishes transient read errors from a write whose outcome is unknown. */
final class StockGatewayHttp
{
    public function __construct(private ?\Closure $transport=null,private ?\Closure $gate=null,private bool $trendyolStage=false){}

    public function request(string $method,string $url,array $headers,?array $payload,int $deadline,bool $writes=false):array
    {
        if($payload!==null&&!array_filter($headers,static fn($header)=>stripos($header,'Content-Type:')===0))$headers[]='Content-Type: application/json';
        $body=$payload===null?null:json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        return $this->body($method,$url,$headers,$body,$deadline,$writes);
    }

    public function csv(string $url,array $headers,string $csv,int $deadline,string $filename='offers.csv'):array
    {
        if(!in_array($filename,['offers.csv','products.csv'],true))throw new \InvalidArgumentException('Dosya adı geçersiz.');
        return $this->upload($url,$headers,$filename,'text/csv; charset=utf-8',$csv,$deadline);
    }

    public function amazonProductSchema(string $url,int $deadline):array
    {
        if(!preg_match('~^https://selling-partner-definitions-prod-dub\.s3\.eu-west-1\.amazonaws\.com/schema/[A-Z0-9_]+\.json/[^\s?#]+\?[^\s#]+$~D',$url))
            throw new \DomainException('Amazon ürün şeması adresi doğrulanamadı.');
        if($deadline<=time())throw new MarketplaceStockFailure(retryable:true);
        return $this->response('GET',$url,['Accept: application/json'],null,$deadline,false);
    }

    public function amazonAccessToken(array $form,int $deadline):array
    {
        return $this->body('POST','https://api.amazon.com/auth/o2/token',
            ['Content-Type: application/x-www-form-urlencoded'],http_build_query($form),$deadline,false);
    }

    public function jsonFile(string $url,array $headers,array $payload,int $deadline):array
    {
        return $this->upload($url,$headers,'products.json','application/json',
            json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$deadline);
    }

    private function upload(string $url,array $headers,string $name,string $type,string $content,int $deadline):array
    {
        $boundary='omnigo'.bin2hex(random_bytes(16));
        $headers[]='Content-Type: multipart/form-data; boundary='.$boundary;
        $body="--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\nContent-Type: $type\r\n\r\n$content\r\n--$boundary--\r\n";
        return $this->body('POST',$url,$headers,$body,$deadline,true);
    }

    private function body(string $method,string $url,array $headers,?string $body,int $deadline,bool $writes):array
    {
        if($deadline<=time())throw new MarketplaceStockFailure(retryable:true);
        $hosts=$this->trendyolStage?['stageapigw.trendyol.com']:['api.n11.com','apigw.trendyol.com','isortagimapi.pazarama.com','integration-api.pttavm.com','koctas.mirakl.net','merchantapi.idefix.com','ide-pimapi.idefiks.net','mpop-sit.hepsiburada.com','mpop.hepsiburada.com','listing-external-sit.hepsiburada.com','listing-external.hepsiburada.com','shipping-external.hepsiburada.com','shipping-external-sit.hepsiburada.com','apis.ciceksepeti.com','sandbox-apis.ciceksepeti.com'];
        if(!$this->trendyolStage)$hosts[]='teknosatr-prod.mirakl.net';
        $host=parse_url($url,PHP_URL_HOST);
        $mediaHost=!$this->trendyolStage&&is_string($host)&&preg_match('/^mediamarkt[a-z0-9-]*\.mirakl\.net$/D',$host);
        $amazonHost=!$this->trendyolStage&&($host==='sellingpartnerapi-eu.amazon.com'||$url==='https://api.amazon.com/auth/o2/token');
        if((!in_array($host,$hosts,true)&&!$mediaHost&&!$amazonHost)||!str_starts_with($url,'https://')||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PORT)!==null)throw new \InvalidArgumentException('Pazaryeri adresi doğrulanamadı.');
        $headers[]='Accept: application/json';
        $send=fn()=>$this->response($method,$url,$headers,$body,$deadline,$writes);
        return $this->gate?($this->gate)($deadline,$writes,$send):$send();
    }

    private function response(string $method,string $url,array $headers,?string $body,int $deadline,bool $writes):array
    {
        $reply=$this->transport
            ?($this->transport)($method,$url,$headers,$body,$deadline)
            :$this->send($method,$url,$headers,$body,$deadline);
        $status=$reply['status']??0;
        if(!is_int($status)||$status<200||$status>=300){
            if(is_int($status)&&($limited=CiceksepetiRateLimit::retryAfter($url,$status,$reply['body']??''))!==null)
                throw new MarketplaceStockFailure(retryable:true,retryAfter:$limited,httpStatus:429);
            $transient=$status===0||$status===408||$status>=500;
            throw new MarketplaceStockFailure($writes&&$transient,$status===429||(!$writes&&$transient),max(5,min(3600,(int)($reply['retryAfter']??30))),$status);
        }
        try{$data=json_decode($reply['body']??'',true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
        catch(\JsonException){throw new MarketplaceStockFailure(uncertain:$writes);}
        if(!is_array($data))throw new MarketplaceStockFailure(uncertain:$writes);
        return $data;
    }

    private function send(string $method,string $url,array $headers,?string $body,int $deadline):array
    {
        $result='';$retryAfter=30;$curl=curl_init($url);
        curl_setopt_array($curl,[
            CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>6,
            CURLOPT_TIMEOUT=>max(1,min(20,$deadline-time())),CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $part)use(&$result):int{
                if(strlen($result)+strlen($part)>8388608)return 0;
                $result.=$part;return strlen($part);
            },
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$retryAfter):int{
                if(preg_match('/^Retry-After:\s*(.+)$/i',trim($line),$matches)){
                    $value=trim($matches[1]);
                    $retryAfter=ctype_digit($value)?(int)$value:max(0,(strtotime($value)?:time())-time());
                }
                return strlen($line);
            },
        ]);
        if($body!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
        try{
            $ok=curl_exec($curl);
            return ['status'=>$ok===false?0:(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'retryAfter'=>$retryAfter,'body'=>$result];
        }finally{curl_close($curl);}
    }
}

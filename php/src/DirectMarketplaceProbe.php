<?php
declare(strict_types=1);
namespace Omnigo;

/** One user-initiated, read-only check. Upstream responses stay on the server. */
final class DirectMarketplaceProbe
{
    public function __construct(private ?\Closure $transport=null){}

    public function verify(string $provider,array $credentials): void
    {
        $valid=match($provider){
            'shopify'=>(new DirectMarketplaceReadClient())->shopify($credentials,time()+25)->verify(),
            'amazontr'=>$this->amazonTurkey($credentials),
            'ciceksepeti'=>$this->ciceksepeti($credentials),
            'mediamarkt'=>$this->mediaMarkt($credentials),
            'teknosa'=>is_array($this->request('https://teknosatr-prod.mirakl.net/api/offers?'.http_build_query([
                'shop_id'=>$credentials['shopId'],'max'=>1,
            ]),['Authorization: '.$credentials['apiKey']])['offers']??null),
        };
        if(!$valid)Http::fail(422,'Pazaryeri erişimi doğrulanamadı. Hesabı, ortamı ve API yetkilerini kontrol edin.');
    }

    private function amazonTurkey(array $config): bool
    {
        $token=$this->request('https://api.amazon.com/auth/o2/token',['Content-Type: application/x-www-form-urlencoded'],[
            'grant_type'=>'refresh_token','client_id'=>$config['clientId'],'client_secret'=>$config['clientSecret'],
            'refresh_token'=>$config['refreshToken'],
        ])['access_token']??null;
        if(!is_string($token)||!preg_match('/^[\x21-\x7e]{1,8192}$/D',$token))return false;
        $result=$this->request('https://sellingpartnerapi-eu.amazon.com/sellers/v1/marketplaceParticipations',[
            'x-amz-access-token: '.$token,'x-amz-date: '.gmdate('Ymd\THis\Z'),
            'User-Agent: OmnigoGlobal/1.0 (Language=PHP)',
        ]);
        if(!is_array($result['payload']??null))return false;
        foreach($result['payload'] as $entry){
            if(($entry['marketplace']['id']??null)==='A33AVAJ2PDY3EV'
                && ($entry['participation']['isParticipating']??false)===true
                && ($entry['participation']['hasSuspendedListings']??false)===false)return true;
        }
        return false;
    }

    private function ciceksepeti(array $config): bool
    {
        $host=$config['environment']==='sandbox'?'sandbox-apis.ciceksepeti.com':'apis.ciceksepeti.com';
        $result=$this->request('https://'.$host.'/api/v1/Categories',[
            'x-api-key: '.$config['apiKey'],'User-Agent: '.$config['sellerId'],
        ]);
        return is_array($result['categories']??null);
    }

    private function mediaMarkt(array $config): bool
    {
        $verified=DirectMarketplaceConnections::validate('mediamarkt',$config);
        $result=$this->request($verified['apiHost'].'/api/offers?'.http_build_query(['shop_id'=>$verified['shopId'],'max'=>1]),[
            'Authorization: '.$verified['apiKey'],
        ]);
        return is_array($result['offers']??null);
    }

    private function request(string $url,array $headers,?array $form=null): array
    {
        $headers[]='Accept: application/json';
        if($this->transport)return ($this->transport)($url,$headers,$form);
        $curl=curl_init($url);
        if($curl===false)Http::fail(502,'Bağlantı kontrolü başlatılamadı.');
        $body='';
        $options=[
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>8,
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body): int{
                if(strlen($body)+strlen($chunk)>8388608)return 0;
                $body.=$chunk;
                return strlen($chunk);
            },
        ];
        if($form!==null){
            $options[CURLOPT_POST]=true;
            $options[CURLOPT_POSTFIELDS]=http_build_query($form);
        }
        curl_setopt_array($curl,$options);
        try{
            $ok=curl_exec($curl);
            $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        }finally{curl_close($curl);}
        if($status===429)Http::fail(429,'Pazaryeri istek sınırına ulaşıldı. Bir süre sonra yeniden kontrol edin.');
        if(in_array($status,[400,401,403],true))Http::fail(422,'API bilgileri veya yetkileri pazaryeri tarafından kabul edilmedi.');
        if(!$ok||$status<200||$status>=300)Http::fail(502,'Pazaryerinden geçerli yanıt alınamadı.');
        $result=json_decode($body,true);
        return is_array($result)?$result:[];
    }
}

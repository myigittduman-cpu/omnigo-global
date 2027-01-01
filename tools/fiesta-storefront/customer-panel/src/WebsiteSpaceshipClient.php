<?php
declare(strict_types=1);
namespace Omnigo;

/** Separate OAuth connection. No general-purpose RPC or account API is exposed. */
final class WebsiteSpaceshipClient
{
    private const AUTH='https://www.spaceship.com/connect/authorize';
    private const ID='https://id.service.spaceship.com/connect/';
    private const RESOURCE='https://mcp.spaceship.com/';
    private const SCOPES='openid offline_access mcp.spaceship.com.read mcp.spaceship.com.write';
    private const VERSION='2025-06-18';
    private ?string $session=null;
    private ?string $protocol=null;
    private int $sequence=0;

    public function __construct(private ?\Closure $transport=null)
    {
        if($transport&&PHP_SAPI!=='cli')throw new \LogicException();
    }

    private function send(string $url,#[\SensitiveParameter] array $data,#[\SensitiveParameter] ?string $bearer=null):array
    {
        $form=$url===self::ID.'token';
        $headers=['Content-Type: '.($form?'application/x-www-form-urlencoded':'application/json'),
            'Accept: '.($bearer?'application/json, text/event-stream':'application/json'),'Expect:'];
        if($bearer){
            if(!preg_match('/^[!-~]{12,32768}$/D',$bearer))Http::fail(409,'Spaceship bağlantısını yenileyin.');
            $headers[]='Authorization: Bearer '.$bearer;
            if($this->session)$headers[]='Mcp-Session-Id: '.$this->session;
            if($this->protocol)$headers[]='MCP-Protocol-Version: '.$this->protocol;
        }
        $payload=$form?http_build_query($data,'','&',PHP_QUERY_RFC3986):json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if($this->transport){
            [$code,$raw,$session]=($this->transport)($url,$payload,$headers);
        }else{
            $curl=curl_init($url);
            if(!$curl)throw new \RuntimeException('Registrar transport');
            $raw='';$session=null;
            try{
                if(!curl_setopt_array($curl,[
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>$headers,
                    CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,CURLOPT_HEADERFUNCTION=>static function($h,string $line)use(&$session):int{
                        if(stripos($line,'mcp-session-id:')===0)$session=trim(substr($line,15));
                        return strlen($line);
                    },CURLOPT_WRITEFUNCTION=>static function($h,string $part)use(&$raw):int{
                        if(strlen($raw)+strlen($part)>1048576)return 0;
                        $raw.=$part;return strlen($part);
                    }
                ])||curl_exec($curl)===false)Http::fail(502,'Spaceship yanıtı alınamadı.');
                $code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
            }finally{curl_close($curl);}
        }
        if($code===401||$code===403||($code===400&&$form))Http::fail(409,'Spaceship satın alma iznini yeniden bağlayın.');
        if($code===429)Http::fail(429,'Spaceship sorgu sınırına ulaşıldı. Birkaç dakika bekleyin.');
        if($code<200||$code>=300)Http::fail(502,'Spaceship isteği tamamlanamadı.');
        if($session!==null&&preg_match('/^[!-~]{1,1024}$/D',$session))$this->session=$session;
        if(($data['method']??null)==='notifications/initialized')return [];
        $reply=json_decode($raw,true,48);
        if(!is_array($reply)&&$bearer){
            foreach(preg_split('/\r?\n\r?\n/',trim($raw)) as $event){
                preg_match_all('/^data: ?(.*)$/m',$event,$lines);
                $message=json_decode(implode("\n",$lines[1]),true,48);
                if(is_array($message)&&isset($message['id'])&&$message['id']===($data['id']??null)){$reply=$message;break;}
            }
        }
        if(!is_array($reply))Http::fail(502,'Spaceship yanıtı doğrulanamadı.');
        if(!$bearer)return $reply;
        if(($reply['id']??null)!==$data['id']||!is_array($reply['result']??null)||!empty($reply['result']['isError']))
            Http::fail(502,'Spaceship işlemi doğrulanamadı. Hesap ve yazma izinlerini kontrol edin.');
        return $reply['result'];
    }

    public function begin(string $redirect,?string $client):array
    {
        if(!$client){
            $response=$this->send(self::ID.'register',[
                'client_name'=>'Omnigo Global - Alan adı tescili','redirect_uris'=>[$redirect],
                'grant_types'=>['authorization_code','refresh_token'],'response_types'=>['code'],
                'token_endpoint_auth_method'=>'none','scope'=>self::SCOPES
            ]);
            $client=$response['client_id']??null;
            if(!is_string($client)||$client===''||strlen($client)>512)Http::fail(502,'Spaceship uygulama kaydı alınamadı.');
        }
        $state=bin2hex(random_bytes(32));$verifier=bin2hex(random_bytes(48));
        $challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
        $url=self::AUTH.'?'.http_build_query(['response_type'=>'code','client_id'=>$client,'redirect_uri'=>$redirect,
            'scope'=>self::SCOPES,'state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256',
            'resource'=>self::RESOURCE],'','&',PHP_QUERY_RFC3986);
        return compact('url','client','state','verifier','redirect');
    }

    public function authorize(#[\SensitiveParameter] array $flow,#[\SensitiveParameter] ?string $code=null):array
    {
        $input=$code!==null?['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>$flow['redirect'],
            'code_verifier'=>$flow['verifier']]:['grant_type'=>'refresh_token','refresh_token'=>$flow['refresh']];
        $tokens=$this->send(self::ID.'token',$input+['client_id'=>$flow['client'],'resource'=>self::RESOURCE]);
        $refresh=$tokens['refresh_token']??$flow['refresh']??null;
        if(empty($tokens['access_token'])||!is_string($tokens['access_token'])||!is_string($refresh)||$refresh===''||
            (int)($tokens['expires_in']??0)<60||
            (isset($tokens['scope'])&&!in_array('mcp.spaceship.com.write',explode(' ',$tokens['scope']),true)))
            Http::fail(409,'Kalıcı Spaceship okuma ve yazma izni alınamadı.');
        return ['client'=>$flow['client'],'access'=>$tokens['access_token'],'refresh'=>$refresh,'until'=>time()+(int)$tokens['expires_in']];
    }

    public function tool(#[\SensitiveParameter] string $access,string $name,#[\SensitiveParameter] array $arguments):array
    {
        if(!in_array($name,['contacts_list','domains_check_availability','domain_register','domains_list','async_operation_get'],true))
            throw new \LogicException('Unexpected registrar operation');
        if(!$this->protocol){
            $init=$this->send(self::RESOURCE.'mcp',['jsonrpc'=>'2.0','id'=>++$this->sequence,'method'=>'initialize',
                'params'=>['protocolVersion'=>self::VERSION,'capabilities'=>(object)[],
                'clientInfo'=>['name'=>'omnigo-domain-registration','version'=>'1.0']]],$access);
            $version=$init['protocolVersion']??'';
            if(!in_array($version,[self::VERSION,'2025-03-26','2025-11-25'],true))Http::fail(502,'Spaceship bağlantı sürümü uyumsuz.');
            $this->protocol=$version;
            $this->send(self::RESOURCE.'mcp',['jsonrpc'=>'2.0','method'=>'notifications/initialized'],$access);
        }
        $result=$this->send(self::RESOURCE.'mcp',['jsonrpc'=>'2.0','method'=>'tools/call','id'=>++$this->sequence,
            'params'=>['name'=>$name,'arguments'=>$arguments]],$access);
        $data=$result['structuredContent']??null;
        if(!is_array($data))Http::fail(502,'Spaceship işlem ayrıntıları eksik.');
        $text=[];
        foreach($result['content']??[] as $item){
            if(($item['type']??null)==='text'&&is_string($item['text']??null)&&!str_contains($item['text'],'confirmationToken'))$text[]=$item['text'];
        }
        return [$data,trim(implode("\n",$text))];
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Marker for a retryable provider failure. Never include credentials or raw responses. */
final class SpaceshipBackoff extends \RuntimeException
{
    public function __construct(public readonly int $seconds){parent::__construct('Temporary DNS service failure');}
}

/** Credentials only reach the DNS records endpoint. No registrar operations. */
final class WebsiteSpaceshipDns
{
    // Some PHP builds omit the two libcurl HTTP/2 error constants.
    private const HTTP2_FAILURES=[16,92];

    public function __construct(
        #[\SensitiveParameter] private string $key,
        #[\SensitiveParameter] private string $secret,
        private ?\Closure $transport=null
    ){
        foreach([$key,$secret] as $value){
            if(!preg_match('/^[\x21-\x7e]{12,512}$/D',$value))Http::fail(400,'Spaceship anahtar çiftini kontrol edin.');
        }
        if(hash_equals($key,$secret))Http::fail(400,'Spaceship anahtarı ve gizli anahtar aynı olamaz.');
    }

    private static function temporary(int $seconds=0):never
    {
        throw new HttpError('Spaceship geçici olarak yanıt vermiyor.',502,new SpaceshipBackoff($seconds));
    }

    private static function retryAfter(string $value):int
    {
        $value=trim($value);
        if(ctype_digit($value))return (int)$value;
        $date=\DateTimeImmutable::createFromFormat(DATE_RFC7231,$value,new \DateTimeZone('UTC'));
        return $date?max(0,$date->getTimestamp()-time()):0;
    }

    /** @return array{int,string,int} */
    private function request(string $name,?array $items=null):array
    {
        if(WebsiteManagedDns::host($name)!=='www.'.$name)Http::fail(400,'Alan adını kontrol edin.');
        $method=$items===null?'GET':'PUT';
        $path='/v1/dns/records/'.rawurlencode($name).($items===null?'?take=500&skip=0':'');
        $body=$items===null?null:json_encode(['force'=>false,'items'=>$items],JSON_THROW_ON_ERROR);
        if($this->transport!==null){
            if(PHP_SAPI!=='cli')throw new \LogicException();
            [$code,$response,$delay]=($this->transport)($method,$path,$body,false)+[2=>0];
            return [$code,$response,$delay];
        }
        $response='';
        $delay=0;
        $curl=curl_init();
        if(!$curl)Http::fail(502,'Spaceship bağlantısı kurulamadı.');
        try{
            $options=[
                CURLOPT_URL=>'https://spaceship.dev/api'.$path,CURLOPT_CUSTOMREQUEST=>$method,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>14,
                CURLOPT_HTTPHEADER=>['X-API-Key: '.$this->key,'X-API-Secret: '.$this->secret,
                    'Accept: application/json','Content-Type: application/json'],
                CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$delay):int{
                    if(stripos($line,'Retry-After:')===0)$delay=self::retryAfter(substr($line,12));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response):int{
                    if(strlen($response)+strlen($chunk)>1048576)return 0;
                    $response.=$chunk;
                    return strlen($chunk);
                }
            ];
            if($body!==null)$options[CURLOPT_POSTFIELDS]=$body;
            if(!curl_setopt_array($curl,$options))Http::fail(502,'Spaceship bağlantısı hazırlanamadı.');
            if(curl_exec($curl)===false){
                if(in_array(curl_errno($curl),[...self::HTTP2_FAILURES,CURLE_COULDNT_RESOLVE_HOST,CURLE_COULDNT_CONNECT,CURLE_OPERATION_TIMEDOUT,
                    CURLE_PARTIAL_FILE,CURLE_GOT_NOTHING,CURLE_SEND_ERROR,CURLE_RECV_ERROR],true))self::temporary($delay);
                Http::fail(502,'Spaceship bağlantısı doğrulanamadı. Lütfen bağlantıyı kontrol edin.');
            }
            return [(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),$response,$delay];
        }finally{curl_close($curl);}
    }

    private static function checkResponse(int $code,int $expected,int $delay):void
    {
        if($code===$expected)return;
        if(in_array($code,[408,425,429,500,502,503,504],true))self::temporary(max($delay,$code===429?60:0));
        if(in_array($code,[401,403],true))Http::fail(409,'Spaceship anahtarlarını ve DNS okuma/yazma izinlerini kontrol edin.');
        if($code===404)Http::fail(409,'Alan adı bağlı Spaceship hesabında bulunamadı.');
        if(in_array($code,[400,409,422],true))Http::fail(409,'Spaceship DNS ayarlarını ve çakışan kayıtları kontrol edin.');
        Http::fail(502,'Spaceship işlemi doğrulanamadı. Biraz sonra yeniden deneyin.');
    }

    private function read(string $domain):array
    {
        [$code,$body,$delay]=$this->request($domain);
        self::checkResponse($code,200,$delay);
        try{$page=json_decode($body,true,24,JSON_THROW_ON_ERROR);}
        catch(\JsonException){Http::fail(502,'Spaceship DNS yanıtı okunamadı.');}
        $rows=$page['items']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>500||($page['total']??null)!==count($rows))
            Http::fail(409,'Tüm DNS kayıtları doğrulanamadı. Otomatik kurulum durdu.');
        return $rows;
    }

    public function check(string $name):void
    {
        // Interactive credential validation has no persisted job. Retry a short read once.
        $started=microtime(true);
        try{$this->read($name);}
        catch(HttpError $error){
            $failure=$error->getPrevious();
            if(!($failure instanceof SpaceshipBackoff)||$failure->seconds>0||microtime(true)-$started>5)throw $error;
            usleep(500000);
            $this->read($name);
        }
    }

    /** Only allow an exact match on retry, never replace customer records. */
    private function missing(string $domain,array $desired,bool $resume):array
    {
        $missing=$desired;
        foreach($this->read($domain) as $rr){
            if(!is_string($rr['name']??null)||!is_string($rr['type']??null))Http::fail(502,'Geçersiz DNS kaydı.');
            $owner=strtolower(rtrim($rr['name'],'.'));
            if($owner===$domain)$owner='@';
            if(str_ends_with($owner,'.'.$domain))$owner=substr($owner,0,-strlen($domain)-1);
            $type=strtoupper($rr['type']);
            if(in_array($owner,['*','*.www'],true)||($owner==='@'&&in_array($type,['A','AAAA','ALIAS','HTTPS','CNAME','URL','REDIRECT'],true)))
                Http::fail(409,'Mevcut site veya genel DNS kaydı korunuyor. Kurulum durdu.');
            if(!isset($desired[$owner]))continue;
            $expected=$desired[$owner];
            $same=$owner==='www'
                ?is_string($rr['cname']??null)&&strtolower(rtrim($rr['cname'],'.'))===$expected['cname']
                :in_array($rr['value']??null,[$expected['value'],'"'.$expected['value'].'"'],true);
            if(!$resume||!isset($missing[$owner])||$type!==$expected['type']||!$same)
                Http::fail(409,'Mevcut www veya sahiplik kaydı korunuyor. Kurulum durdu.');
            unset($missing[$owner]);
        }
        return array_values($missing);
    }

    public function records(array $row,bool $write,\Closure $vacant):void
    {
        $host=WebsiteManagedDns::host($row['host']);
        $name=substr($host,4);
        if(!preg_match('/^[a-f0-9]{32}$/D',$row['revision'])||
            $row['target']!=='og-'.substr($row['revision'],0,24).'.pages.dev'||
            !preg_match('/^[a-f0-9]{48}$/D',$row['token']))Http::fail(409,'Mağaza kaydı doğrulanamadı.');
        $desired=[
            'www'=>['type'=>'CNAME','name'=>'www','cname'=>$row['target'],'ttl'=>300],
            '_omnigo.www'=>['type'=>'TXT','name'=>'_omnigo.www','value'=>'omnigo-site='.$row['token'],'ttl'=>300]
        ];
        $missing=$this->missing($name,$desired,$write);
        if(!$missing)return;
        if(in_array('www',array_column($missing,'name'),true))$vacant($host);
        if(!$write)return;
        if($this->missing($name,$desired,true)!==$missing)Http::fail(409,'Spaceship kayıtları değişti. Lütfen yeniden kontrol edin.');
        [$code,,$delay]=$this->request($name,$missing);
        self::checkResponse($code,204,$delay);
        if($this->missing($name,$desired,true))self::temporary();
    }
}

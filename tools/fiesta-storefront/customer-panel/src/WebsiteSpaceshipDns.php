<?php
declare(strict_types=1);
namespace Omnigo;

/** Credentials only reach the DNS records endpoint. No registrar operations. */
final class WebsiteSpaceshipDns
{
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

    /** @return array{int,string} */
    private function request(string $name,?array $items=null):array
    {
        if(WebsiteManagedDns::host($name)!=='www.'.$name)Http::fail(400,'Alan adını kontrol edin.');
        $method=$items===null?'GET':'PUT';
        $path='/v1/dns/records/'.rawurlencode($name).($items===null?'?take=500&skip=0':'');
        $body=$items===null?null:json_encode(['force'=>false,'items'=>$items],JSON_THROW_ON_ERROR);
        if($this->transport!==null){
            if(PHP_SAPI!=='cli')throw new \LogicException();
            return ($this->transport)($method,$path,$body,false);
        }
        $response='';
        $curl=curl_init();
        if(!$curl)Http::fail(502,'Spaceship bağlantısı kurulamadı.');
        try{
            $options=[
                CURLOPT_URL=>'https://spaceship.dev/api'.$path,CURLOPT_CUSTOMREQUEST=>$method,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>14,
                CURLOPT_HTTPHEADER=>['X-API-Key: '.$this->key,'X-API-Secret: '.$this->secret,
                    'Accept: application/json','Content-Type: application/json'],
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response):int{
                    if(strlen($response)+strlen($chunk)>1048576)return 0;
                    $response.=$chunk;
                    return strlen($chunk);
                }
            ];
            if($body!==null)$options[CURLOPT_POSTFIELDS]=$body;
            if(!curl_setopt_array($curl,$options)||curl_exec($curl)===false)
                Http::fail(502,'Spaceship yanıtı alınamadı. Yeniden denediğinizde önce mevcut kayıtlar kontrol edilir.');
            return [(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),$response];
        }finally{curl_close($curl);}
    }

    private static function checkResponse(int $code,int $expected):void
    {
        if($code===$expected)return;
        if(in_array($code,[401,403],true))Http::fail(409,'Spaceship anahtarlarını ve DNS okuma/yazma izinlerini kontrol edin.');
        if($code===404)Http::fail(409,'Alan adı bağlı Spaceship hesabında bulunamadı.');
        if(in_array($code,[400,409,422],true))Http::fail(409,'Spaceship DNS ayarlarını ve çakışan kayıtları kontrol edin.');
        Http::fail(502,'Spaceship işlemi doğrulanamadı. Biraz sonra yeniden deneyin.');
    }

    private function read(string $domain):array
    {
        [$code,$body]=$this->request($domain);
        self::checkResponse($code,200);
        try{$page=json_decode($body,true,24,JSON_THROW_ON_ERROR);}
        catch(\JsonException){Http::fail(502,'Spaceship DNS yanıtı okunamadı.');}
        $rows=$page['items']??null;
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>500||($page['total']??null)!==count($rows))
            Http::fail(409,'Tüm DNS kayıtları doğrulanamadı. Otomatik kurulum durdu.');
        return $rows;
    }

    public function check(string $name):void
    {
        $this->read($name);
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
        [$code]=$this->request($name,$missing);
        self::checkResponse($code,204);
        if($this->missing($name,$desired,true))Http::fail(502,'Spaceship kayıtlarının yayınlanması bekleniyor. Yeniden kontrol edin.');
    }
}

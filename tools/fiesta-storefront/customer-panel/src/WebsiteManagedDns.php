<?php
declare(strict_types=1);
namespace Omnigo;

/** Only new records in a single verified zone. No DNS update or deletion methods. */
final class WebsiteManagedDns
{
    private ?WebsitePagesApi $api;
    private ?WebsiteSpaceshipDns $spaceship;

    public function __construct(private string $account,#[\SensitiveParameter] ?string $token,private ?\Closure $transport=null,
        #[\SensitiveParameter] ?array $spaceship=null)
    {
        $this->api=$token===null?null:new WebsitePagesApi($account,$token,$transport);
        $this->spaceship=$spaceship?new WebsiteSpaceshipDns($spaceship['key'],$spaceship['secret'],$transport):null;
        if(!$this->api&&!$this->spaceship)Http::fail(409,'DNS bağlantısını tekrar kurun.');
    }

    public static function host(mixed $input):string
    {
        $raw=WebsiteDomains::hostname($input);
        $host=str_starts_with($raw,'www.')?$raw:'www.'.$raw;
        if(strlen($host)>244||substr_count($host,'.')<2||str_starts_with($host,'www.www.')||
            preg_match('/\.(?:pages\.dev|workers\.dev|fiestaankastre\.com|omnigoglobal\.com)$/D',$host))
            Http::fail(400,'Mağazanızın ana alan adını veya www adresini girin.');
        return $host;
    }

    private function zones(?string $name):array
    {
        if(!$this->api)Http::fail(409,'Cloudflare DNS bağlantısını kontrol edin.');
        $query='?account.id='.$this->account.'&per_page=1'.($name?'&name='.rawurlencode($name):'');
        $rows=$this->api->zoneRequest('GET','/zones'.$query);
        if(!array_is_list($rows)||count($rows)>1)Http::fail(502,'Cloudflare alan adı listesi doğrulanamadı.');
        foreach($rows as $zone)$this->identity($zone,$name);
        return $rows;
    }

    public function check():void
    {
        $zones=$this->zones(null);
        if($zones)$this->api->zoneRequest('GET','/zones/'.$zones[0]['id'].'/dns_records?per_page=1');
    }

    private function identity(array $zone,?string $name,?string $id=null):void
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$zone['id']??'')||($zone['account']['id']??null)!==$this->account||
            ($name!==null&&(($zone['name']??null)!==$name||($zone['type']??null)!=='full'))||
            ($id!==null&&$zone['id']!==$id))
            Http::fail(409,'Cloudflare hesabı veya alan adı farklı. Kurulum durduruldu.');
    }

    /** Check external DNS before provisioning a zone, including aliases and wildcard answers. */
    private function lookup(string $host,string $type):array
    {
        if($this->transport!==null){
            if(PHP_SAPI!=='cli')throw new \LogicException();
            [$status,$body]=($this->transport)('GET','/lookup/'.$host.'/'.$type,null,false);
        }else{
            $h=curl_init();$body='';
            if(!$h)throw new \RuntimeException('DNS service unavailable');
            try{
                $ok=curl_setopt_array($h,[
                    CURLOPT_URL=>'https://cloudflare-dns.com/dns-query?name='.rawurlencode($host).'&type='.$type,
                    CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
                    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>6,CURLOPT_CONNECTTIMEOUT=>3,
                    CURLOPT_HTTPHEADER=>['Accept: application/dns-json'],
                    CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                        if(strlen($body)+strlen($chunk)>32768)return 0;
                        $body.=$chunk;
                        return strlen($chunk);
                    }
                ]);
                $status=$ok&&curl_exec($h)!==false?(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE):0;
            }finally{curl_close($h);}
        }
        $data=json_decode($body,true,16);
        if($status!==200||!in_array($data['Status']??null,[0,3],true)||!empty($data['TC'])||
            !is_array($data['Answer']??[])||strtolower(rtrim($data['Question'][0]['name']??'','.'))!==$host)
            Http::fail(502,'Mevcut DNS kayıtları doğrulanamadı. Değişiklik yapılmadı. Yeniden deneyin.');
        return $data['Answer']??[];
    }

    private function vacant(string $host):void
    {
        foreach(['A','AAAA','CNAME'] as $type){
            if($this->lookup($host,$type))Http::fail(409,$host.' mevcut bir siteye yönleniyor. DNS kayıtları korunuyor.');
        }
    }

    private function usesSpaceship(string $domain):bool
    {
        $servers=[];
        foreach($this->lookup($domain,'NS') as $response){
            if(($response['type']??null)!==2||strtolower(rtrim($response['name']??'','.'))!==$domain||
                !is_string($response['data']??null))Http::fail(409,'Ad sunucuları doğrulanamadı.');
            $servers[]=strtolower(rtrim($response['data'],'.'));
        }
        sort($servers);
        return $servers===['launch1.spaceship.net','launch2.spaceship.net'];
    }

    public function prepare(array $row,array $state):array
    {
        $host=self::host($row['host']);$name=substr($host,4);
        if(!isset($state['zoneId'])&&$this->spaceship&&$this->usesSpaceship($name)){
            $this->spaceship->records($row,false,$this->vacant(...));
            $state['provider']='spaceship';
            $state['nameservers']=[];
            return $state;
        }
        if(!$this->api||($state['provider']??null)==='spaceship')
            Http::fail(409,'Bu alan adı Spaceship DNS kullanmıyor. Mevcut ayarlar korundu.');
        $zone=$this->zones($name)[0]??null;
        if(!$zone){
            if($this->spaceship)Http::fail(409,'Alan adı Spaceship DNS veya bağlı Cloudflare hesabında doğrulanamadı. DNS ayarları korunuyor.');
            if(isset($state['zoneId']))Http::fail(409,'Alan adı artık bağlı Cloudflare hesabında bulunamadı.');
            $this->vacant($host);
            if(!$this->lookup($name,'NS'))Http::fail(409,'Alan adı kayıtlı görünmüyor. Önce alan adınızı kaydedin.');
            $zone=$this->api->zoneRequest('POST','/zones',['account'=>['id'=>$this->account],'name'=>$name,'type'=>'full']);
        }
        $this->identity($zone,$name,$state['zoneId']??null);
        $state['zoneId']=$zone['id'];
        if(!empty($zone['paused'])||!in_array($zone['status']??'', ['pending','initializing','active'],true))
            Http::fail(409,'Cloudflare alan adı etkin değil. Durumunu kontrol edin.');
        $state['nameservers']=[];
        if(($zone['status']??null)!=='active'){
            $servers=$zone['name_servers']??[];
            if(!is_array($servers)||count($servers)<2)Http::fail(409,'Ad sunucuları hazırlanıyor. Biraz sonra tekrar deneyin.');
            foreach($servers as $ns){
                if(!is_string($ns)||!preg_match('/^[a-z0-9.-]+\.ns\.cloudflare\.com$/D',$ns))Http::fail(409,'Ad sunucuları doğrulanamadı.');
            }
            if(empty($state['delegationChecked']))$this->vacant($host);
            $state['delegationChecked']=true;
            $state['nameservers']=array_values($servers);
        }else{
            $this->records($row,$state,false);
            $this->vacant($host);
        }
        return $state;
    }

    private function read(string $path,string $name):array
    {
        $rows=$this->api->zoneRequest('GET',$path.'?name='.rawurlencode($name).'&per_page=100');
        if(!array_is_list($rows)||count($rows)>=100)Http::fail(409,'DNS kaydı tekil olarak doğrulanamadı.');
        foreach($rows as $record){
            if(($record['name']??null)!==$name)Http::fail(409,'Beklenmeyen alan adı. DNS değiştirilmedi.');
        }
        return $rows;
    }

    private function matches(array $actual,array $record):bool
    {
        if(($actual['type']??null)!==$record['type'])return false;
        $value=$actual['content']??null;
        return $value===$record['content']||($record['type']==='TXT'&&$value==='"'.$record['content'].'"');
    }

    public function records(array $row,array $state,bool $write):void
    {
        if(($state['provider']??'')==='spaceship'){
            if(!$this->spaceship||isset($state['zoneId'])||!$this->usesSpaceship(substr(self::host($row['host']),4)))
                Http::fail(409,'Spaceship bağlantısı veya ad sunucuları değişti. Kurulum durduruldu.');
            $this->spaceship->records($row,$write,$this->vacant(...));
            return;
        }
        if(!$this->api)Http::fail(409,'Cloudflare DNS bağlantısını kontrol edin.');
        $host=self::host($row['host']);$name=substr($host,4);$id=$state['zoneId']??'';
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))Http::fail(409,'Cloudflare alan adı bulunamadı.');
        $zone=$this->api->zoneRequest('GET','/zones/'.$id);
        $this->identity($zone,$name,$id);
        if(($zone['status']??null)!=='active'||!empty($zone['paused']))Http::fail(409,'Cloudflare alan adı etkin değil.');
        $path='/zones/'.$id.'/dns_records';
        $desired=[
            ['name'=>$host,'type'=>'CNAME','content'=>$row['target'],'proxied'=>true,'ttl'=>1],
            ['name'=>'_omnigo.'.$host,'type'=>'TXT','content'=>'omnigo-site='.$row['token'],'ttl'=>1]
        ];
        $missing=[];
        foreach($desired as $record){
            $rows=$this->read($path,$record['name']);
            if(!$rows){$missing[]=$record;continue;}
            $actual=$rows[0];
            if(count($rows)!==1||!$this->matches($actual,$record))
                Http::fail(409,$record['name'].' üzerinde mevcut DNS kaydı var. Kayıt korunuyor, kurulum durduruldu.');
        }
        if($missing&&$missing[0]['name']===$host&&$this->read($path,'*.'.$name))
            Http::fail(409,'Genel DNS kaydı www adresini kapsıyor. Yönlendirme değiştirilmedi.');
        if(!$write||!$missing)return;
        if($missing[0]['name']===$host)$this->vacant($host);
        foreach($missing as $record){
            // Retry lost responses by reading the exact value before every create.
            $found=$this->read($path,$record['name']);
            if($found)Http::fail(409,'DNS kaydı değişti. Kurulumu yeniden kontrol edin.');
            $this->api->zoneRequest('POST',$path,$record);
            $saved=$this->read($path,$record['name']);
            if(count($saved)!==1||!$this->matches($saved[0],$record))
                Http::fail(409,'Eklenen DNS kaydı doğrulanamadı. Kayıtları kontrol edin.');
        }
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** The account token never travels to a user-selected origin or into a deployment. */
final class WebsitePagesApi
{
    private string $projects;
    public function __construct(string $account,#[\SensitiveParameter] private string $token,private ?\Closure $transport=null)
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$account)||!preg_match('/^[A-Za-z0-9_.-]{24,256}$/D',$token))
            Http::fail(400,'Cloudflare hesap kimliğini ve API belirtecini kontrol edin.');
        $this->projects='/accounts/'.$account.'/pages/projects';
    }

    private function request(string $method,string $path,?array $input=null,#[\SensitiveParameter] ?string $jwt=null,bool $form=false):array
    {
        $body=$input===null?null:($form?$input:json_encode($input,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        if($this->transport!==null){
            if(PHP_SAPI!=='cli')throw new \LogicException();
            [$status,$raw]=($this->transport)($method,$path,$body,$jwt!==null);
        }else{
            $handle=curl_init();
            if(!$handle)throw new \RuntimeException('Cloudflare transport');
            $raw='';
            try{
                $headers=['Authorization: Bearer '.($jwt??$this->token),'Accept: application/json','Expect:'];
                if($body!==null&&!$form)$headers[]='Content-Type: application/json';
                $options=[
                    CURLOPT_URL=>'https://api.cloudflare.com/client/v4'.$path,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_PROXY=>'',CURLOPT_HTTPHEADER=>$headers,CURLOPT_CUSTOMREQUEST=>$method,
                    CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>($body===null?10:25),
                    CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$raw):int{
                        if(strlen($raw)+strlen($chunk)>4194304)return 0;
                        $raw.=$chunk;return strlen($chunk);
                    }
                ];
                if($body!==null)$options[CURLOPT_POSTFIELDS]=$body;
                if(!curl_setopt_array($handle,$options)||curl_exec($handle)===false)
                    Http::fail(502,'Cloudflare yanıt vermedi. Bağlantıyı kontrol edip tekrar deneyin.');
                $status=(int)curl_getinfo($handle,CURLINFO_RESPONSE_CODE);
            }finally{curl_close($handle);}
        }
        $reply=json_decode($raw,true,64);
        if(str_starts_with($path,'/zones')&&($status<200||$status>=300||($reply['success']??false)!==true)){
            if($status===401||$status===403)Http::fail(403,'Cloudflare DNS erişimi reddedildi. Hesap ve belirteç kapsamını kontrol edin.');
            if($status===429)Http::fail(429,'Cloudflare sorgu sınırına ulaşıldı. Biraz sonra yeniden deneyin.');
            if($method==='POST'&&$path==='/zones')Http::fail(409,'Cloudflare alan adını ekleyemedi. Alan adını, hesabı ve bölge ekleme yetkisini kontrol edin.');
            Http::fail(502,'Cloudflare DNS işlemi tamamlanamadı. Mevcut kayıtları kontrol edip yeniden deneyin.');
        }
        if($status===401||$status===403)Http::fail(403,'Cloudflare erişimi reddedildi. Hesap kimliğini ve Pages düzenleme iznini kontrol edin.');
        if($status===429)Http::fail(429,'Cloudflare işlem sınırına ulaşıldı. Biraz bekleyip tekrar deneyin.');
        if($status<200||$status>=300||($reply['success']??false)!==true){
            if($method==='POST'&&str_ends_with($path,'/domains'))Http::fail(409,'Alan adı eklenemedi. Başka bir Pages projesine bağlı olup olmadığını kontrol edin.');
            if($path===$this->projects)Http::fail(409,'Yeni Pages projesi açılamadı. Hesabın proje kotasını ve Pages düzenleme iznini kontrol edin.');
            Http::fail(502,'Cloudflare işlemi tamamlamadı. Hesabı, proje durumunu ve Pages yetkisini kontrol edin.');
        }
        $result=$reply['result']??[];
        if(!is_array($result))throw new \UnexpectedValueException('Cloudflare response');
        return $result;
    }

    public function zoneRequest(string $method,string $path,?array $payload=null):array
    {
        if(!in_array($method,['GET','POST'],true)||!str_starts_with($path,'/zones'))throw new \LogicException('Unexpected DNS operation');
        return $this->request($method,$path,$payload);
    }

    public function check():void
    {
        $result=$this->request('GET',$this->projects.'?per_page=1');
        if(!array_is_list($result))Http::fail(502,'Pages hesap bilgisi doğrulanamadı.');
    }

    public function create(string $name):array
    {
        return $this->request('POST',$this->projects,['name'=>$name,'production_branch'=>'main']);
    }

    public function project(string $name):array
    {
        return $this->request('GET',$this->projects.'/'.rawurlencode($name));
    }

    public function deploy(string $name,string $marker,array $files):array
    {
        $path=$this->projects.'/'.rawurlencode($name);
        $jwt=$this->request('GET',$path.'/upload-token')['jwt']??'';
        if(!is_string($jwt)||!preg_match('/^[a-zA-Z0-9._-]{20,8192}$/D',$jwt))throw new \UnexpectedValueException('Upload session');
        $hashes=['hashes'=>array_keys($files['assets'])];
        $missing=$this->request('POST','/pages/assets/check-missing',$hashes,$jwt);
        if(!array_is_list($missing))throw new \UnexpectedValueException('Asset status');
        $payload=[];
        foreach($missing as $hash){
            if(!is_string($hash)||!isset($files['assets'][$hash]))throw new \UnexpectedValueException('Unknown asset');
            $payload[$hash]=$files['assets'][$hash];
        }
        if($payload)$this->request('POST','/pages/assets/upload',array_values($payload),$jwt);
        $this->request('POST','/pages/assets/upsert-hashes',$hashes,$jwt);
        return $this->request('POST',$path.'/deployments',[
            'manifest'=>json_encode($files['manifest'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),
            'branch'=>'main','commit_message'=>$marker,
            '_routes.json'=>new \CURLStringFile($files['routes'],'_routes.json','application/json'),
            '_worker.js'=>new \CURLStringFile($files['worker'],'_worker.js','application/javascript+module')
        ],null,true);
    }

    public function deployment(string $name,string $id):array
    {
        return $this->request('GET',$this->projects.'/'.rawurlencode($name).'/deployments/'.rawurlencode($id));
    }

    public function domainActive(string $name,string $host):bool
    {
        $domains=$this->request('GET',$this->projects.'/'.rawurlencode($name).'/domains');
        foreach($domains as $domain){
            if(($domain['name']??null)===$host)return ($domain['status']??null)==='active';
        }
        return false;
    }

    public function attach(string $name,string $host):void
    {
        $path=$this->projects.'/'.rawurlencode($name).'/domains';
        $domains=$this->request('GET',$path);
        foreach($domains as $domain)if(($domain['name']??null)===$host)return;
        if($domains)Http::fail(409,'Bu Pages projesi başka bir alana bağlanmış. İşlem durduruldu.');
        $result=$this->request('POST',$path,['name'=>$host]);
        if(($result['name']??null)!==$host)Http::fail(502,'Cloudflare alan adını doğrulamadı.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class GmailWorkspace
{
    private const SCOPE='https://www.googleapis.com/auth/gmail.modify';
    private const PERMANENT_DELETE_SCOPE='https://mail.google.com/';
    private const BASE='https://gmail.googleapis.com/gmail/v1/users/me/';
    private const TOKEN='https://oauth2.googleapis.com/token';

    public function __construct(private Database $db,private array $settings,private string $origin,private DeliveryCipher $cipher,private ?\Closure $transport=null){}

    public function status(int $company,int $owner):array
    {
        $settings=$this->settings($company,$owner);
        $account=$settings?$this->account($company,$owner,$settings):null;
        return ['available'=>$settings!==null,'email'=>$account['email']??null,
            'configuredEmail'=>$settings['email']??null,'canEmptyTrash'=>($account['canEmptyTrash']??false)===true];
    }

    public function assignment(int $company,int $owner):array
    {
        $key=$this->assignmentKey($company,$owner);
        $saved=$this->stored($key);
        $entry=$saved?$this->cipher->open($company,$key,$saved):[];
        return ['email'=>$entry['email']??null,'clientId'=>$entry['client_id']??null,
            'hasSecret'=>!empty($entry['client_secret']),'connected'=>$this->status($company,$owner)['email']!==null];
    }

    public function assign(int $company,int $owner,array $body):array
    {
        $value=$body['email']??null;
        $client=$body['clientId']??'';
        $secret=$body['clientSecret']??'';
        if(!is_string($value)||!is_string($client)||!is_string($secret))Http::fail(400,'Posta kutusu bilgileri geçersiz.');
        $email=strtolower(trim($value));
        $client=trim($client);
        $secret=trim($secret);
        $shared=$this->settings['allowed_email']??'';
        if($email!==''&&(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL)||strcasecmp($email,$shared)===0))
            Http::fail(400,'Kullanıcıya ait farklı ve geçerli bir Gmail adresi girin.');
        if($client!==''&&!preg_match('/^[a-zA-Z0-9_-]{1,180}\.apps\.googleusercontent\.com$/D',$client))
            Http::fail(400,'Google OAuth istemci kimliği geçersiz.');
        if(strlen($secret)>256||($secret!==''&&($client===''||!preg_match('/^[A-Za-z0-9_-]+$/D',$secret))))
            Http::fail(400,'Google OAuth istemci anahtarı geçersiz.');
        $key=$this->assignmentKey($company,$owner);
        $this->db->transaction(function()use($company,$owner,$key,$email,$client,$secret,$shared){
            $saved=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            $old=$saved?$this->cipher->open($company,$key,$saved['preference_value']):[];
            if($email===''){
                $this->disconnect($company,$owner);
                $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
                return;
            }
            if($client===''&&(str_ends_with($email,'@gmail.com')||$shared===''||strrchr($email,'@')!==strrchr($shared,'@')))
                Http::fail(400,'Bu adres için yetkili bir Google OAuth istemcisi ve anahtarı girin.');
            $effectiveSecret=$secret!==''?$secret:($client===''||$client!==($old['client_id']??null)?'':($old['client_secret']??''));
            if($client!==''&&$effectiveSecret==='')Http::fail(400,'OAuth istemci anahtarını girin.');
            if($email===($old['email']??null)&&$client===($old['client_id']??null)&&$effectiveSecret===($old['client_secret']??null))return;
            $this->disconnect($company,$owner);
            $this->write($key,$this->cipher->seal($company,$key,['email'=>$email,'client_id'=>$client,
                'client_secret'=>$effectiveSecret,'binding'=>self::encode(random_bytes(24))]));
        });
        return $this->assignment($company,$owner);
    }

    public function authorize(int $company,int $owner,array $actor,bool $emptyTrash=false,bool $managed=false):string
    {
        $settings=$this->settings($company,$owner);
        if(!$settings)Http::fail(503,'Bu posta kutusu için Google bağlantı ayarları tanımlı değil.');
        $state=self::encode(random_bytes(32));
        $verifier=self::encode(random_bytes(32));
        $key=$this->stateKey($state);
        $now=time();
        $request=['company'=>$company,'owner'=>$owner,'actor'=>(int)$actor['id'],'role'=>$actor['role'],
            'session'=>$actor['token'],'binding'=>$settings['binding'],'issued'=>$now,'verifier'=>$verifier,'emptyTrash'=>$emptyTrash,'managed'=>$managed];
        $this->db->run("DELETE FROM application_preferences WHERE preference_key LIKE 'gmail:oauth:%' AND updated<?",[($now-600)*1000]);
        $this->db->transaction(function()use($key,$company,$owner,$request){
            $this->write($key,$this->cipher->seal(0,$key,$request));
            $this->write($this->pendingKey($company,$owner),$key);
        });
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id'=>$settings['client_id'],'redirect_uri'=>$this->callbackUrl(),'response_type'=>'code',
            'scope'=>$emptyTrash?self::PERMANENT_DELETE_SCOPE:self::SCOPE,'state'=>$state,'code_challenge'=>self::encode(hash('sha256',$verifier,true)),
            'code_challenge_method'=>'S256','access_type'=>'offline','prompt'=>'consent select_account',
            'login_hint'=>$settings['email'],
        ],'','&',PHP_QUERY_RFC3986);
    }

    public function accept(string $state,string $code,Security $security):void
    {
        if(!preg_match('/^[A-Za-z0-9_-]{43}$/D',$state)||$code===''||strlen($code)>4096)Http::fail(400,'Google bağlantı isteği geçersiz.');
        $key=$this->stateKey($state);
        $sealed=$this->db->transaction(function()use($key){
            $record=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            if(!$record)Http::fail(400,'Google bağlantı isteğinin süresi doldu.');
            $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$key]);
            return $record['preference_value'];
        });
        $request=$this->cipher->open(0,$key,$sealed);
        $company=(int)$request['company'];
        $owner=(int)$request['owner'];
        $actor=(int)$request['actor'];
        $session=$this->db->one('SELECT u.* FROM sessions s JOIN users u ON s.user_id=u.id WHERE s.token=? AND s.user_id=? AND s.expires>?',
            [$request['session'],$actor,time()]);
        if($request['issued']<time()-600||!$session||$session['role']!==$request['role']||!$security->active($actor)
            ||WebsiteSession::isSiteOnlyAccount($session)||WebsiteAccountScope::matches($this->db,$session)
            ||($owner===0?$session['role']!=='admin':empty($request['managed'])&&($owner!==$actor||$company!==(int)$session['company_id'])))
            Http::fail(403,'Gmail bağlantısını başlatan oturum sona erdi.');
        if(!empty($request['managed'])&&($session['role']!=='admin'||!self::managedOwner($this->db,$security,$company,$owner)))
            Http::fail(403,'Bu mağazanın posta kutusu artık yönetilemiyor.');
        $settings=$this->settings($company,$owner);
        if(!$settings||!hash_equals($settings['binding'],$request['binding']))Http::fail(409,'Posta kutusu ayarları değişti.');
        $tokens=$this->token($settings,['grant_type'=>'authorization_code','code'=>$code,'code_verifier'=>$request['verifier'],'redirect_uri'=>$this->callbackUrl()]);
        $refresh=$tokens['refresh_token']??null;
        $scopes=explode(' ',(string)($tokens['scope']??''));
        $canEmptyTrash=in_array(self::PERMANENT_DELETE_SCOPE,$scopes,true);
        if(!empty($request['emptyTrash'])&&!$canEmptyTrash)
            Http::fail(403,'Google kalıcı silme yetkisini vermedi.');
        if(!is_string($refresh)||$refresh===''||(!$canEmptyTrash&&!in_array(self::SCOPE,$scopes,true)))
            Http::fail(409,'Google gelen kutusu ve gönderim yetkisini vermedi.');
        $profile=$this->google('GET',self::BASE.'profile',$this->access($tokens));
        $email=$profile['emailAddress']??null;
        if(!is_string($email)||!filter_var($email,FILTER_VALIDATE_EMAIL))Http::fail(502,'Google hesap adresi doğrulanamadı.');
        if(strcasecmp($email,$settings['email'])!==0)Http::fail(403,'Google’da tanımlı e-posta hesabını seçin.');
        $link=$this->key($company,$owner);
        $pending=$this->pendingKey($company,$owner);
        $this->db->transaction(function()use($pending,$key,$link,$company,$email,$refresh,$settings,$canEmptyTrash){
            $row=$this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$pending]);
            if(($row['preference_value']??null)!==$key)Http::fail(409,'Son başlattığınız Google bağlantısını kullanın.');
            $this->write($link,$this->cipher->seal($company,$link,['email'=>$email,'refresh'=>$refresh,'binding'=>$settings['binding'],'canEmptyTrash'=>$canEmptyTrash]));
            $this->db->run('DELETE FROM application_preferences WHERE preference_key=?',[$pending]);
        });
    }

    public function gmail(int $company,int $owner,bool $emptyTrash=false):\Closure
    {
        $settings=$this->settings($company,$owner);
        $account=$settings?$this->account($company,$owner,$settings):null;
        if(!$account)Http::fail(409,'Önce Gmail hesabınızı bağlayın.');
        if($emptyTrash&&($account['canEmptyTrash']??false)!==true)Http::fail(403,'Çöp kutusunu boşaltmak için Google’da kalıcı silme izni verin.');
        $tokens=$this->token($settings,['grant_type'=>'refresh_token','refresh_token'=>$account['refresh']]);
        if($emptyTrash&&isset($tokens['scope'])&&!in_array(self::PERMANENT_DELETE_SCOPE,explode(' ',(string)$tokens['scope']),true))
            Http::fail(403,'Çöp kutusunu boşaltmak için Google’daki kalıcı silme iznini yenileyin.');
        $token=$this->access($tokens);
        return fn(string $method,string $path,?array $data=null):array=>$this->google($method,self::BASE.$path,$token,$data);
    }

    public function disconnect(int $company,int $owner):void
    {
        $this->db->run('DELETE FROM application_preferences WHERE preference_key IN (?,?)',[$this->key($company,$owner),$this->pendingKey($company,$owner)]);
    }

    public static function managedOwner(Database $db,Security $security,int $company,int $owner):bool
    {
        if($company<1||$owner<1)return false;
        $target=$db->one("SELECT * FROM users WHERE id=? AND company_id=? AND role='client'",[$owner,$company]);
        return $target&&$security->active($owner)&&!WebsiteSession::isSiteOnlyAccount($target)&&!WebsiteAccountScope::matches($db,$target);
    }

    private function settings(int $company,int $owner):?array
    {
        $origin=$this->settings['callback_origin']??$this->origin;
        if(empty($this->settings['enabled'])||!is_string($origin)||!str_starts_with($origin,'https://'))return null;
        $defaults=['client_id'=>$this->settings['client_id']??'','client_secret'=>$this->settings['client_secret']??''];
        if($owner===0){
            $email=$this->settings['allowed_email']??'';
            $options=$defaults+['email'=>$email,'binding'=>hash('sha256',$defaults['client_id']."\n".$email)];
        }else{
            $key=$this->assignmentKey($company,$owner);
            $saved=$this->stored($key);
            if(!$saved)return null;
            $options=$this->cipher->open($company,$key,$saved);
            if($options['client_id']==='')$options=array_replace($options,$defaults);
        }
        return filter_var($options['email'],FILTER_VALIDATE_EMAIL)&&str_ends_with($options['client_id'],'.apps.googleusercontent.com')
            &&$options['client_secret']!==''?$options:null;
    }

    private function account(int $company,int $owner,array $settings):?array
    {
        $key=$this->key($company,$owner);
        $saved=$this->stored($key);
        if(!$saved)return null;
        $account=$this->cipher->open($company,$key,$saved);
        return ($account['binding']??null)===$settings['binding']&&strcasecmp($account['email'],$settings['email'])===0?$account:null;
    }

    private function callbackUrl():string{return rtrim($this->settings['callback_origin']??$this->origin,'/').'/api/gmail/callback';}
    private function key(int $company,int $owner):string{return "gmail:account:$company:$owner";}
    private function pendingKey(int $company,int $owner):string{return "gmail:selection:$company:$owner";}
    private function stateKey(string $state):string{return 'gmail:oauth:'.substr(hash('sha256',$state),0,52);}
    private function assignmentKey(int $company,int $owner):string{return "gmail:assignment:$company:$owner";}
    private function stored(string $key):?string
    {
        return $this->db->one('SELECT preference_value FROM application_preferences WHERE preference_key=?',[$key])['preference_value']??null;
    }
    private function write(string $key,string $value):void
    {
        $updated=(int)round(microtime(true)*1000);
        $upsert=$this->db->mysql()?'ON DUPLICATE KEY UPDATE preference_value=VALUES(preference_value),updated=VALUES(updated),version=version+1'
            :'ON CONFLICT(preference_key) DO UPDATE SET preference_value=excluded.preference_value,updated=excluded.updated,version=version+1';
        $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?) '.$upsert,[$key,$value,$updated]);
    }

    private function token(array $settings,array $form):array
    {
        return $this->request('POST',self::TOKEN,['Content-Type: application/x-www-form-urlencoded'],
            http_build_query($form+['client_id'=>$settings['client_id'],'client_secret'=>$settings['client_secret']]));
    }

    private function access(array $token):string
    {
        $value=$token['access_token']??null;
        if(!is_string($value)||!preg_match('/^[A-Za-z0-9._~+\/=-]{1,8192}$/D',$value))Http::fail(502,'Google bağlantısı doğrulanamadı.');
        return $value;
    }

    private function google(string $method,string $url,string $token,?array $data=null):array
    {
        return $this->request($method,$url,['Authorization: Bearer '.$token,'Content-Type: application/json'],
            $data===null?null:json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    }

    private function request(string $method,string $url,array $headers,?string $body):array
    {
        $result=$this->transport?($this->transport)($method,$url,$headers,$body):$this->send($method,$url,$headers,$body);
        if(($result['status']??0)===400&&$url===self::TOKEN)Http::fail(409,'Google bağlantısını yeniden yetkilendirin.');
        if(($result['status']??0)===429)Http::fail(429,'Google geçici olarak işlem sınırına ulaştı.');
        if(($result['status']??0)<200||$result['status']>=300)Http::fail(502,'Gmail isteği tamamlanamadı.');
        if($url===self::BASE.'messages/batchDelete'&&$result['body']==='')return [];
        try{$data=json_decode($result['body'],true,40,JSON_THROW_ON_ERROR);}
        catch(\JsonException){Http::fail(502,'Gmail yanıtı okunamadı.');}
        if(!is_array($data))Http::fail(502,'Gmail yanıtı doğrulanamadı.');
        return $data;
    }

    private function send(string $method,string $url,array $headers,?string $body):array
    {
        $curl=curl_init($url);$out='';
        $options=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,
            CURLOPT_HTTPHEADER=>[...$headers,'Accept: application/json'],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $part)use(&$out):int{
                if(strlen($out)+strlen($part)>8388608)return 0;
                $out.=$part;return strlen($part);
            }];
        if($body!==null)$options[CURLOPT_POSTFIELDS]=$body;
        curl_setopt_array($curl,$options);
        try{if(curl_exec($curl)===false)Http::fail(502,'Google sunucusuna erişilemedi.');
            return ['status'=>curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'body'=>$out];}
        finally{curl_close($curl);}
    }

    public static function encode(string $value):string{return rtrim(strtr(base64_encode($value),'+/','-_'),'=');}
}

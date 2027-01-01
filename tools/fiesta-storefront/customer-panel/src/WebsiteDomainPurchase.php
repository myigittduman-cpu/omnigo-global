<?php
declare(strict_types=1);
namespace Omnigo;

/** The only billed transition is a foreground, single-use owner confirmation. */
final class WebsiteDomainPurchase
{
    private Database $registry;
    private DeliveryCipher $cipher;
    private WebsiteSpaceshipClient $client;
    private int $owner;
    private const REVIEW='Tescil sonucu kesinleşmedi. Yeniden ödeme göndermeden Spaceship siparişlerini kontrol edin.';
    private const CHANGED='Fiyat, süre veya ödeme bilgisi değişti. Tahsilat yapılmadı. Güncel fiyatı yeniden onaylayın.';

    public function __construct(private Database $db,private string $storage,private ?\Closure $transport=null)
    {
        $this->registry=WebsitePanelMember::registry($db)??Http::fail(503,'Web erişim kaydı açılamadı.');
        $this->client=new WebsiteSpaceshipClient($transport);
        $this->cipher=new DeliveryCipher($storage.'/backup.key');
    }

    private function locked(\Closure $operation):mixed
    {
        $lock=fopen($this->storage.'/website-registration.lock','c');
        if(!$lock)throw new \RuntimeException('Registration lock');
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))Http::fail(409,'Başka bir tescil işlemi sürüyor. Biraz sonra kontrol edin.');
            $this->registry->run('CREATE TABLE IF NOT EXISTS website_registration (
                slot TEXT PRIMARY KEY, owner_id INTEGER NOT NULL, payload TEXT NOT NULL, updated INTEGER NOT NULL)');
            return $operation();
        }finally{fclose($lock);}
    }

    private function read(string $slot):array
    {
        $row=$this->registry->one('SELECT payload FROM website_registration WHERE slot=? AND owner_id=?',[$slot,$this->owner]);
        return $row?$this->cipher->open($this->owner,'domain:'.$slot,$row['payload']):[];
    }

    private function save(string $slot,#[\SensitiveParameter] array $value):void
    {
        $this->registry->run('INSERT INTO website_registration(slot,owner_id,payload,updated) VALUES(?,?,?,?)
            ON CONFLICT(slot) DO UPDATE SET owner_id=excluded.owner_id,payload=excluded.payload,updated=excluded.updated',
            [$slot,$this->owner,$this->cipher->seal($this->owner,'domain:'.$slot,$value),time()]);
    }

    private function access():string
    {
        $auth=$this->read('auth');
        if(!$auth)Http::fail(409,'Önce Spaceship satın alma bağlantısını onaylayın.');
        if($auth['until']<=time()+45){
            $auth=$this->client->authorize($auth);
            $this->save('auth',$auth);
        }
        return $auth['access'];
    }

    private function contact(#[\SensitiveParameter] string $access):string
    {
        [$contacts]=$this->client->tool($access,'contacts_list',['take'=>100,'skip'=>0]);
        $items=$contacts['items']??[];
        if(!is_array($items)||count($items)!==($contacts['total']??null))Http::fail(409,'Spaceship kayıt sahibi listesi doğrulanamadı.');
        $matches=[];
        foreach($items as $item){
            $name=mb_strtolower(trim((string)($item['organization']??'')));
            $email=strtolower(trim((string)($item['email']??'')));
            if(preg_match('/^omnigo global(?:\s|$)/u',$name)&&str_ends_with($email,'@omnigoglobal.com')&&
                preg_match('/^[A-Za-z0-9]{27,32}$/D',$item['contactId']??''))$matches[]=$item['contactId'];
        }
        if(count($matches)!==1)Http::fail(409,'Spaceship’te Omnigo Global unvanlı ve kurumsal e-posta adresli tek bir kayıt sahibi bulunmalı.');
        return $matches[0];
    }

    private function binding():string
    {
        return hash('sha256',$_SERVER['HTTP_X_CSRF_TOKEN']??'');
    }

    private function connect():array
    {
        $origin=PortalConfiguration::load(dirname(__DIR__).'/config.php')['portals']['admin'];
        $client=$this->read('client')['id']??null;
        $flow=$this->client->begin($origin.'/spaceship-return.html',$client);
        $this->save('client',['id'=>$flow['client']]);
        $this->save('oauth',$flow+['expires'=>time()+600,'binding'=>$this->binding()]);
        return ['url'=>$flow['url'],'state'=>$flow['state']];
    }

    private function callback(#[\SensitiveParameter] array $input):array
    {
        $flow=$this->read('oauth');
        if(!$flow||$flow['expires']<time()||$this->binding()!==$flow['binding']||
            !is_string($input['state']??null)||!hash_equals($flow['state'],$input['state'])||
            !is_string($input['code']??null)||!preg_match('/^[!-~]{6,4096}$/D',$input['code']))
            Http::fail(409,'Bağlantı onayının süresi dolmuş veya oturum değişmiş.');
        $this->save('oauth',[]);
        $auth=$this->client->authorize($flow,$input['code']);
        $this->contact($auth['access']);
        $this->save('quote',[]);
        $this->save('auth',$auth);
        return ['connected'=>true];
    }

    public function action(array $actor,#[\SensitiveParameter] array $input):array
    {
        WebsiteOwnerAccess::requireOwner($this->db,$actor);
        $this->owner=(int)$actor['id'];
        return $this->locked(function()use($actor,$input){
            switch($input['action']??null){
                case 'status':return ['connected'=>(bool)$this->read('auth')];
                case 'connect':return $this->connect();
                case 'callback':return $this->callback($input);
                case 'disconnect':
                    foreach(['auth','oauth','quote'] as $key)$this->save($key,[]);
                    return ['connected'=>false];
                case 'quote':return $this->quote($input);
                case 'purchase':return $this->purchase($actor,$input);
                default:Http::fail(400,'Geçersiz tescil işlemi.');
            }
        });
    }

    private static function domain(array $input):string
    {
        $domain=substr(WebsiteManagedDns::host($input['hostname']??null),4);
        if(preg_match('/(^|\.)(?:omnigodeneme\.shop|example\.(?:org|com|net))$/D',$domain))
            Http::fail(400,'Bu alan adı yeni tescile kapalı.');
        return $domain;
    }

    private function connection():string
    {
        $config=(new WebsitePages($this->db,$this->registry,$this->storage))->status(0);
        if(!$config['connected']||!$config['spaceshipConnected']||!$config['spaceshipChecked'])
            Http::fail(409,'Web erişiminden Spaceship DNS hesabını doğrulayın.');
        return $config['revision'];
    }

    private function available(string $domain):void
    {
        $host='www.'.$domain;
        if($this->registry->one('SELECT company_id FROM website_owner_domains WHERE host=?',[$host])||
            $this->db->one('SELECT company_id FROM website_projects WHERE domain=? OR domain=?',[$host,$domain]))
            Http::fail(409,'Bu alan adı mevcut bir mağazaya bağlı.');
    }

    private static function amount(mixed $price):int
    {
        $amount=$price['amount']??null;
        if(($price['currency']??null)!=='USD'||($price['pricedYears']??null)!==1||($price['isPremium']??null)!==false||
            (!is_int($amount)&&!is_float($amount))||!is_finite($amount)||$amount<=0||$amount>PHP_INT_MAX/100||
            abs($amount*100-round($amount*100))>0.000001)
            Http::fail(409,'Standart bir yıllık toplam kesinleşmedi. Satın alma kapalı.');
        return (int)round($amount*100);
    }

    private function quote(array $input):array
    {
        $domain=self::domain($input);
        $previous=$this->read('order:'.$domain);
        $company=$previous['id']??null;
        if($previous&&($previous['state']!=='changed'||$company!==($input['company']??null)))
            Http::fail(409,'Mevcut tescil kaydını Web erişiminden kontrol edin. İkinci ödeme başlatılamaz.');
        $this->save('quote',[]);
        $connection=$this->connection();
        if(!$previous)$this->available($domain);
        $access=$this->access();
        [$response]=$this->client->tool($access,'domains_check_availability',['domains'=>[$domain]]);
        $item=$response['results'][0]??[];
        if(($item['domain']??null)!==$domain||($item['result']??null)!=='available')
            Http::fail(409,($item['result']??'')==='taken'?'Bu alan adı alınmış.':'Alan adı uygunluğu doğrulanamadı.');
        if(!empty($item['premiumPricing'])||($item['price']['isPremium']??null)!==false)
            Http::fail(409,'Premium veya fiyatı belirsiz alan adları satın alınamaz.');
        if(($item['minRegisterPeriodInYears']??null)!==1||($item['maxRegisterPeriodInYears']??0)<1)
            Http::fail(409,'Bu alan adı için bir yıllık tescil doğrulanamadı.');
        $contact=$this->contact($access);
        $arguments=['domain'=>$domain,'years'=>1,'autoRenew'=>false,'privacy'=>['level'=>'high','userConsent'=>true],
            'contacts'=>array_fill_keys(['registrant','admin','tech','billing'],$contact)];
        [$preview,$description]=$this->client->tool($access,'domain_register',$arguments);
        if(($preview['status']??null)==='payment_unavailable')Http::fail(409,'Spaceship’te kullanılabilir ödeme yöntemi yok.');
        $token=$preview['confirmationToken']??'';
        $method=$preview['paymentSource']??'';
        $details=$preview['disclosure']??[];
        if(($preview['status']??null)!=='confirmation_required'||($preview['domain']??null)!==$domain||($preview['years']??null)!==1||
            !is_string($token)||$token===''||strlen($token)>4096||!is_string($method)||$method===''||$description===''||
            str_contains($description,$token)||empty($details['seller']['summary'])||empty($details['refundsAndCancellation'])||
            count($details['terms']??[])<2||($details['renewal']['automatic']??false)!==false)
            Http::fail(409,'Fiyat, ödeme yöntemi veya satış koşulları kesinleşmedi. Satın alma kapalı.');
        $cents=self::amount($preview['price']??null);
        $quote=bin2hex(random_bytes(24));$expires=time()+120;
        $this->save('quote',compact('domain','arguments','connection','token','quote','company','cents','expires')+['binding'=>$this->binding()]);
        return compact('domain','quote','cents','method','expires','description');
    }

    private function create(array $actor,mixed $data):int
    {
        if(!is_array($data))Http::fail(400,'Mağaza bilgileri eksik.');
        $name=Validation::text($data['name']??null,'Firma adı',150);
        return CustomerOnboarding::create($this->db,$actor,$name,$data['shipmentStartDate']??null,
            $data['modules']??null,$data['marketplaces']??null,$data['workspacePages']??null,
            $data['initialPolicy']??null,$data['shippingScope']??null,$data['setupOptions']??null,$data['profile']??null,
            $data['stockSourceModel']??null,$data['servicePreferences']??null);
    }

    private function finish(array $order,string $message):void
    {
        $this->registry->transaction(function()use($order,$message){
            $this->save('order:'.$order['domain'],$order);
            $this->registry->run("UPDATE website_pages_jobs SET message=?,checked=0 WHERE company_id=? AND revision=? AND phase='registration'",
                [$message,$order['id'],$order['revision']]);
        });
    }

    private function purchase(array $actor,array $input):array
    {
        $domain=self::domain($input);
        $slot='order:'.$domain;
        $existing=$this->read($slot);
        $quote=$this->read('quote');
        if(!$quote||$quote['expires']<=time()||$quote['domain']!==$domain||$quote['binding']!==$this->binding()||
            $quote['quote']!==($input['quote']??null)||$quote['cents']!==($input['cents']??null)||
            $quote['company']!==($input['company']??null)||$quote['connection']!==$this->connection()||
            ($input['confirm']??null)!==true||($existing&&($existing['state']!=='changed'||$existing['id']!==$quote['company'])))
            Http::fail(409,'Teklif artık geçerli değil. Ödeme isteğini tekrarlamadan önce mağaza ve tescil durumunu kontrol edin.');
        $access=$this->access();
        if($this->contact($access)!==$quote['arguments']['contacts']['registrant'])
            Http::fail(409,'Kayıt sahibi değişti. Fiyatı yeniden alın.');
        if(!$existing)$this->available($domain);
        $this->save('quote',[]);
        $id=$existing['id']??$this->create($actor,$input['store']??null);
        $login=[];
        $order=['id'=>$id,'domain'=>$domain,'state'=>'preparing','started'=>time(),'cents'=>$quote['cents'],
            'contact'=>$quote['arguments']['contacts']['registrant']];
        try{
            $this->save($slot,$order);
            if(!$existing){
                $login=(new WebsiteOwnerDomain($this->db,$this->storage))->quickStart($actor,$id,[
                    'hostname'=>$domain,'connection'=>$quote['connection']
                ],true);
            }
            $job=$this->registry->one("SELECT j.revision FROM website_pages_jobs j JOIN website_owner_domains d
                ON j.revision=d.revision AND j.company_id=d.company_id
                WHERE d.company_id=? AND d.actor_id=? AND d.host=? AND d.active=0 AND j.phase='registration'",
                [$id,$this->owner,'www.'.$domain]);
            if(!$job||$quote['expires']<=time()||$this->connection()!==$quote['connection'])
                Http::fail(409,'Kurulum doğrulanamadı.');
            $order['revision']=$job['revision'];
            WebsiteOwnerOperations::audit($this->db,$id,$actor,'Alan adı alımı onaylandı · '.number_format($quote['cents']/100,2,'.','').' USD',$domain);
            // Commit the intent before sending. An interruption is an unknown outcome, never a retry.
            $order['state']='unknown';
            $this->save($slot,$order);
        }catch(\Throwable $e){
            error_log('Registration preparation failed '.get_class($e));
            return ['id'=>$id,'state'=>'stopped','message'=>'Mağaza açıldı. Ödeme gönderilmedi. Web erişiminden kurulumu kontrol edin.']+$login;
        }
        try{
            [$result,$receipt]=$this->client->tool($access,'domain_register',$quote['arguments']+[
                'confirmationToken'=>$quote['token'],'confirmationResponse'=>'accept'
            ]);
            $status=$result['status']??null;
            if(in_array($status,['confirmation_required','price_unavailable','payment_unavailable','cancelled'],true)){
                $order['state']='changed';
                $this->finish($order,self::CHANGED);
                return ['id'=>$id,'state'=>'changed','message'=>self::CHANGED]+$login;
            }
            if($status==='pending'&&($result['domain']??null)===$domain&&($result['years']??null)===1&&
                preg_match('/^(?:async:)?[a-zA-Z0-9-]{1,64}$/D',$result['operationId']??'')&&
                self::amount($result['price']??null)===$quote['cents']){
                $order['state']='pending';
                $order['operation']=$result['operationId'];
                $this->finish($order,'');
                return ['id'=>$id,'state'=>'pending','message'=>'Ödeme isteği alındı. Tescil doğrulandığında web kurulumu otomatik başlayacak.',
                    'receipt'=>str_contains($receipt,$quote['token'])?'':$receipt]+$login;
            }
        }catch(\Throwable $e){error_log('Registration outcome unknown '.get_class($e));}
        $this->finish($order,self::REVIEW);
        return ['id'=>$id,'state'=>'unknown','message'=>self::REVIEW]+$login;
    }

    /** Polling only. A verified order and domain ownership are both required for DNS. */
    public function progress(array $row):bool
    {
        $this->owner=(int)$row['actor_id'];
        return $this->locked(function()use($row){
            $domain=substr($row['host'],4);
            $slot='order:'.$domain;
            $order=$this->read($slot);
            if(!$order||$order['id']!==(int)$row['company_id']||($order['revision']??null)!==$row['revision'])
                Http::fail(409,'Mağaza ve tescil kaydını kontrol edin.');
            if($order['state']==='confirmed')return true;
            if($order['state']==='changed')Http::fail(409,self::CHANGED);
            if($order['state']!=='pending')Http::fail(409,self::REVIEW);
            try{
                $access=$this->access();
                [$operation]=$this->client->tool($access,'async_operation_get',['operationId'=>$order['operation']]);
                $phase=$operation['status']??null;
                if(($operation['operationId']??null)!==$order['operation']||!in_array($phase,['pending','success'],true))
                    Http::fail(409,self::REVIEW);
                if($phase==='pending'&&$order['started']>time()-3600)return false;
                if($phase!=='success')Http::fail(409,self::REVIEW);
                [$list]=$this->client->tool($access,'domains_list',['domain'=>$domain]);
                $item=$list['items'][0]??[];
                if((!$item||($item['lifecycleStatus']??null)==='creating')&&$order['started']>time()-3600)return false;
                if(count($list['items']??[])!==1||($item['name']??null)!==$domain||($item['lifecycleStatus']??null)!=='registered'||
                    ($item['autoRenew']??null)!==false||($item['isPremium']??null)!==false||($item['privacyProtection']['level']??null)!=='high'||
                    ($item['contacts']['registrant']??null)!==$order['contact']||($item['nameservers']['provider']??null)!=='basic'||
                    !empty($item['suspensions']))Http::fail(409,'Tescil, kayıt sahibi, gizlilik, yenileme ve Spaceship DNS ayarlarını kontrol edin.');
                if(!in_array($item['verificationStatus']??null,[null,'success'],true))
                    Http::fail(409,'Spaceship kayıt sahibi e-postasını doğrulayıp kuruluma devam edin.');
            }catch(HttpError $error){
                if(in_array($error->getCode(),[429,502],true)&&$order['started']>time()-1800)return false;
                throw $error;
            }
            $order['state']='confirmed';
            $this->save($slot,$order);
            WebsiteOwnerOperations::audit($this->db,$order['id'],['id'=>$this->owner],'Alan adı tescili doğrulandı',$domain);
            return true;
        });
    }
}

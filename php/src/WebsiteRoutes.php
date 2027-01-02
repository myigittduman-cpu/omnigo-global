<?php
declare(strict_types=1);
namespace Omnigo;
require_once __DIR__.'/FiestaDepotCatalog.php';
require_once __DIR__.'/WebsiteOrders.php';

final class WebsiteRoutes
{
    public function __construct(private Database $db,private Security $security){}
    /** Project only customer-facing availability, never quantities, reasons or provider identifiers. */
    private function stockFlags(array $data):array
    {
        $key=$data['key']??'';
        if($key!==FiestaWebOrders::PROJECT||($data['company']??4)!==4||empty($data['site']['catalog']))return $data;
        $catalog=$data['site']['catalog'];
        $available=WebsiteOrderStock::enabled($key)
            ?(new WebsiteOrderStock($this->db))->availability(4,$key,array_column($catalog,'sku')):[];
        $flags=[];
        foreach($catalog as $item)$flags[$item['key']]=($available[$item['sku']][0]??0)>0;
        $data['stockFlags']=$flags;
        return $data;
    }

    private function paytrSetup(int $company,string $key,string $method):array
    {
        if($company!==4||$key!=='911adc486e89d8de30d32593c3d41066')Http::fail(404,'Mağaza bulunamadı.');
        if(!in_array($method,['GET','PATCH'],true))Http::fail(405,'Geçersiz işlem.');
        $scope='website-paytr:'.$key;
        $storage=dirname(__DIR__).'/storage/';
        $path=$storage.'website-paytr-'.$key.'.enc';
        $cipher=new DeliveryCipher($storage.'backup.key');
        $stored=is_file($path);
        if($stored){
            $raw=file_get_contents($path);
            if($raw===false)Http::fail(503,'Bağlantı ayarları okunamadı.');
            $config=$cipher->open($company,$scope,$raw);
        }
        if($method==='GET')return ['stored'=>$stored,'verified'=>$stored&&!empty($config['directVerified']),'live'=>!empty($config['callbackReady'])];
        $body=Http::body(1200);
        if($stored&&($body['action']??'')==='callbackReady'&&!empty($config['directVerified'])){
            $config['callbackReady']=true;
        }elseif($stored&&($body['action']??'')!=='verify')Http::fail(409,'Mevcut bağlantı korunuyor.');
        if(!$stored){
            foreach(['merchantId','merchantKey','merchantSalt'] as $name){
                $value=$body[$name]??'';
                if(!is_string($value)||!preg_match($name==='merchantId'?'/^[1-9]\d{1,19}$/D':'/^[\x21-\x7e]{8,128}$/D',$value)||str_contains($value,'****'))Http::fail(400,'Mağaza bilgilerini kontrol edin.');
                $config[$name]=$value;
            }
        }
        $diagnostic='transport';$verified=$this->paytrProbe($config,$diagnostic);
        if(!$verified&&$stored)return ['stored'=>true,'verified'=>false,'live'=>!empty($config['callbackReady']),'diagnostic'=>$diagnostic];
        $config['directVerified']=$verified;
        $sealed=$cipher->seal($company,$scope,$config);
        $tmp=tempnam($storage,'pay-');
        if(!$tmp)Http::fail(503,'Özel depolama kullanılamıyor.');
        try{
            if(!chmod($tmp,0600)||file_put_contents($tmp,$sealed,LOCK_EX)!==strlen($sealed))Http::fail(503,'Bağlantı kaydedilemedi.');
            if(!$stored){
                if(!link($tmp,$path))Http::fail(409,'Ayarlar değişti. Sayfayı yenileyin.');
            }elseif(!rename($tmp,$path))Http::fail(503,'Doğrulama kaydedilemedi.');
        }finally{if(is_file($tmp))unlink($tmp);}
        return ['stored'=>true,'verified'=>$verified,'live'=>!empty($config['callbackReady'])];
    }

    private function paytrProbe(array $config,string &$diagnostic):bool
    {
        if(!function_exists('curl_init'))return false;
        $oid='OGCHECK'.bin2hex(random_bytes(12));
        $data=['merchant_id'=>$config['merchantId'],'merchant_oid'=>$oid,
            'paytr_token'=>base64_encode(hash_hmac('sha256',$config['merchantId'].$oid.$config['merchantSalt'],$config['merchantKey'],true))];
        $handle=curl_init('https://www.paytr.com/odeme/durum-sorgu');
        if(!$handle)return false;
        try{
            curl_setopt_array($handle,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($data,'','&',PHP_QUERY_RFC3986),
                CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
            $raw=curl_exec($handle);
            if(!is_string($raw)||curl_getinfo($handle,CURLINFO_HTTP_CODE)!==200)return false;
            $result=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
            $reason=(string)($result['err_msg']??$result['reason']??'');
            $diagnostic='provider-'.(int)($result['err_no']??0);
            return ($result['status']??'')==='error'&&preg_match('/merchant_oid ile ba[sş]ar[iı]l[iı] [oö]deme bulunamad[iı]/iu',$reason)===1;
        }catch(\Throwable){return false;}
        finally{curl_close($handle);}
    }



    private function serviceDraft(int $company,string $key,string $tool,string $method,array $project):array
    {
        $definitions=json_decode(<<<'JSON'
{"smsDraft":["Toplu SMS Gönderimi","SMS sağlayıcısı ve alıcı izinleri doğrulanmadan gönderim yapılamaz.",[["SMS başlığı","sender"],["Kitle","choice",["İzinli üyeler","İzinli bayiler","İzinli aboneler"]],["Mesaj","long"]]],"cardOffer":["Kredi Kartı Özel İndirim","Kampanya hesabı örnektir. Ödeme sırasında indirim uygulanmaz.",[["Ödeme kuruluşu"],["Alt sınır (TL)","amount"],["İndirim (%)","rate"],["Üst sınır (TL)","amount"],["Başlangıç","date"],["Bitiş","date"]]],"cardLink":["Kredi Kartı Ayarları","Sanal POS ve banka onayı gerekir. Kart bilgisi veya gizli anahtar girmeyin.",[["Ödeme kuruluşu"],["Ortam","choice",["Test","Üretim"]],["3D Secure","choice",["Zorunlu","Kuruluş kuralı"]],["Taksitler","multi",["Tek çekim","2","3","4","6","9","12"]]]],"openCampaign":["ChatGPT Reklam Yönetimi","Hedef ürünü ve bütçeyi planlayın. Reklam hesabına gönderim yapılmaz.",[["Kampanya adı"],["Katalog ürünü","product"],["Reklam metni","long"],["Günlük bütçe (TL)","amount"],["Başlangıç","date"],["Bitiş","date"]]],"iyzCampaign":["iyzads tek tıkla reklam","iyzads hesabı ve reklam onayı gereklidir. Harcama yapılmaz.",[["Kampanya adı"],["Katalog ürünü","product"],["Reklam metni","long"],["Günlük bütçe (TL)","amount"],["Başlangıç","date"],["Bitiş","date"]]],"reviewsLink":["Google Müşteri Yorumları","Mağaza kimliğini ve teslimat sonrası anket zamanını belirleyin. Rozet yayınlanmaz.",[["Merchant Center kimliği","digits"],["Rozet konumu","choice",["Sağ alt","Sol alt","Gizli"]],["Tahmini teslim süresi (gün)","days"]]],"gaLink":["Google Analytics Dönüşüm","Ölçüm kimliği ve izin verilen olayları seçin. Ziyaretçi verisi aktarılmaz.",[["Ölçüm kimliği (G-…)","ga"],["Olaylar","multi",["Sayfa görüntüleme","Ürün görüntüleme","Arama","Sepete ekleme","Sepet görüntüleme","Ödeme başlatma","Satın alma","Kayıt olma"]]]],"adsLink":["Google Ads Dönüşüm","Dönüşüm kimliği ve olay etiketlerini eşleştirin. Etiket yüklenmez.",[["Dönüşüm kimliği (AW-…)","ads"],["Satın alma etiketi","optionalId"],["Ödeme başlatma etiketi","optionalId"],["Sepete ekleme etiketi","optionalId"],["Kayıt olma etiketi","optionalId"],["İletişim etiketi","optionalId"]]],"metaLink":["Facebook Dönüşüm","Meta olaylarını planlayın. Erişim anahtarı girmeyin.",[["Piksel kimliği","digits"],["Olaylar","multi",["Sayfa görüntüleme","Ürün görüntüleme","Arama","Sepete ekleme","Sepet görüntüleme","Ödeme başlatma","Satın alma","Kayıt olma"]],["Test olay kodu","optionalId"]]],"tiktokLink":["Tiktok Dönüşüm","TikTok olaylarını seçin. Piksel kurulumu ve hesap bağlantısı gerekir.",[["Piksel kimliği","id"],["Olaylar","multi",["Sayfa görüntüleme","Ürün görüntüleme","Arama","Sepete ekleme","Sepet görüntüleme","Ödeme başlatma","Satın alma","Kayıt olma"]]]],"openLink":["ChatGPT Dönüşüm","Hedefleme ve dönüşüm olayları için piksel bağlantısı gerekir.",[["Piksel kimliği","id"],["Hedef ortam","choice",["Test","Üretim"]],["Olaylar","multi",["Sayfa görüntüleme","Ürün görüntüleme","Arama","Sepete ekleme","Sepet görüntüleme","Ödeme başlatma","Satın alma","Kayıt olma"]]]],"clarityLink":["Microsoft Clarity","Proje kimliğini ve maskeleme tercihini belirtin. Oturum kaydı başlamaz.",[["Proje kimliği","id"],["Maskeleme","choice",["Sıkı","Dengeli"]]]],"studioDraft":["AI Studio","Katalogdan ürün seçip görsel üretim talimatı hazırlayın. Model bağlantısı olmadan görsel oluşturulmaz.",[["Katalog ürünü","product"],["Bileşen","choice",["Ürün görseli","Banner","Kategori görseli"]],["En boy oranı","choice",["1:1","16:9","4:5","9:16"]],["Görsel talimatı","long"]]],"aiRules":["Yapay Zeka Yönetimi","İçerik üretim tercihlerini belirleyin. Ürün bilgileri bir modele gönderilmez.",[["Üslup","choice",["Kurumsal","Sade","Teknik"]],["Dil","choice",["Türkçe","İngilizce","Almanca"]],["Kullanım alanı","multi",["Ürün açıklaması","SEO başlığı","Kategori metni","Blog yazısı"]],["Yazım kuralları","long"]]],"socialLink":["Sosyal Medya İle Giriş Yönetimi","Uygulama kimliğini kaydedin. Sağlayıcı doğrulaması yapılana kadar sosyal giriş kapalıdır.",[["Sağlayıcı","choice",["Google","Facebook","Apple"]],["İstemci kimliği","id"]]],"mailAccount":["E-Mail Hesapları","Gönderici ve sunucu bilgilerini hazırlayın. Şifre girmeyin. Posta sunucusuna bağlanılmaz.",[["Gönderici adı"],["E-posta","email"],["SMTP sunucusu","host"],["Bağlantı","choice",["STARTTLS · 587","TLS · 465"]]]],"mailingDraft":["Toplu Mail Servisi","İzinli hedef grubu seçin. Mesaj yalnızca önizlenir ve taslak olarak saklanır.",[["Kitle","choice",["İzinli üyeler","İzinli bayiler","İzinli aboneler"]],["Konu"],["Mesaj","long"]]],"telegramLink":["Telegram Bildirimi","Bildirimleri ve hedef sohbeti belirleyin. Bot anahtarı girmeyin. Gönderim kapalıdır.",[["Sohbet kimliği","chat"],["Bildirimler","multi",["Yeni sipariş","İptal","İade","Ödeme bildirimi","Ürün talebi"]]]],"consentLink":["İYS Ayarları","Marka ve iletişim kanallarını tanımlayın. Bu işlem izin oluşturmaz ve İYS’ye kayıt göndermez.",[["İYS marka kodu","digits"],["İYS hizmet sağlayıcı kodu","digits"],["İletişim kanalları","multi",["SMS","E-posta","Arama"]]]]}
JSON,true,10,JSON_THROW_ON_ERROR);
        if(!isset($definitions[$tool])||!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Ayar bulunamadı.');
        if(!in_array($method,['GET','PATCH'],true))Http::fail(405,'Geçersiz işlem.');
        $spec=$definitions[$tool];
        $write=$method==='PATCH';
        if($write){
            $body=Http::body(24000);
            $values=$body['values']??null;
            if(!is_int($body['revision']??null)||!is_array($values)||!array_is_list($values)||count($values)!==count($spec[2]))Http::fail(400,'Formu yeniden açın.');
            foreach($spec[2] as $i=>$field){
                $type=$field[1]??'text';
                $value=$values[$i];
                $error=$field[0].' alanını kontrol edin.';
                if($type==='multi'){
                    if(!is_array($value)||!array_is_list($value)||!$value||count($value)>count($field[2]))Http::fail(400,$error);
                    foreach($value as $v)if(!in_array($v,$field[2],true))Http::fail(400,$error);
                    $values[$i]=array_values(array_unique($value));
                    continue;
                }
                if(!is_string($value)||mb_strlen($value)>($type==='long'?3000:180)||str_contains($value,chr(0)))Http::fail(400,$error);
                $v=$values[$i]=trim($value);
                if($v===''&&$type==='optionalId')continue;
                $valid=match($type){
                    'choice'=>in_array($v,$field[2],true),
                    'product'=>in_array($v,array_column(json_decode($project['payload'],true,32,JSON_THROW_ON_ERROR)['catalog'],'key'),true),
                    'email'=>filter_var($v,FILTER_VALIDATE_EMAIL),
                    'host'=>str_contains($v,'.')&&filter_var($v,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME),
                    'chat'=>preg_match('/^-?[0-9]{1,20}$/D',$v),
                    'id','optionalId'=>preg_match('/^[a-zA-Z0-9_.-]{1,180}$/D',$v),
                    'ga'=>preg_match('/^G-[A-Z0-9]{4,24}$/D',$v),
                    'ads'=>preg_match('/^AW-[0-9]{3,24}$/D',$v),
                    'digits'=>preg_match('/^[0-9]{1,32}$/D',$v),
                    'days'=>ctype_digit($v)&&(int)$v<=365,
                    'sender'=>mb_strlen($v)<=11&&$v!=='',
                    'rate','amount'=>preg_match('/^[0-9]{1,9}([.][0-9]{1,2})?$/D',$v)&&($type!=='rate'||((float)$v>0&&(float)$v<=100)),
                    'date'=>preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$v)&&checkdate((int)substr($v,5,2),(int)substr($v,8),(int)substr($v,0,4)),
                    default=>$v!==''
                };
                if(!$valid)Http::fail(400,$error);
            }
            if(in_array($tool,['cardOffer','openCampaign','iyzCampaign'],true)&&$values[5]<$values[4])Http::fail(400,'Bitiş tarihi başlangıçtan önce olamaz.');
        }
        $file=dirname(__DIR__).'/storage/web-services-'.$company.'-'.$key;
        $tmp=null;$lock=null;
        try{
            $lock=fopen($file.'.lock','c');
            if(!$lock||!flock($lock,$write?LOCK_EX:LOCK_SH))throw new \RuntimeException();
            $cipher=new DeliveryCipher(dirname(__DIR__).'/storage/backup.key');
            $purpose='web-services:'.$key;
            $state=[];
            if(is_file($file)){
                $raw=file_get_contents($file);
                if($raw===false)throw new \RuntimeException();
                $state=$cipher->open($company,$purpose,$raw);
            }
            $record=$state[$tool]??['revision'=>0,'values'=>[],'updated'=>null];
            if($write){
                if($body['revision']!==$record['revision'])Http::fail(409,'Taslak değişti. Sayfayı yenileyip tekrar deneyin.');
                $state[$tool]=$record=['revision'=>$record['revision']+1,'values'=>$values,'updated'=>gmdate('c')];
                $raw=$cipher->seal($company,$purpose,$state);
                $tmp=tempnam(dirname($file),'draft-');
                if(!$tmp||!chmod($tmp,0600)||file_put_contents($tmp,$raw)!==strlen($raw)||!rename($tmp,$file))throw new \RuntimeException();
            }
            $response = ['spec'=>$spec,'draft'=>$record];
            if ($method === 'GET' && in_array($tool, ['aiRules','studioDraft'], true)) {
                return FiestaStudio::local()->decorate($company, $key, $tool, $project, $state, $response);
            }
            return $response;
        }catch(HttpError $e){throw $e;}
        catch(\Throwable $e){Http::fail(503,'Mağaza ayarlarına erişilemedi. Lütfen tekrar deneyin.');}
        finally{
            if($tmp&&is_file($tmp))unlink($tmp);
            if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);}
        }
    }
    public function publicHandle(string $path,string $method):void
    {
        if ($path === '/api/website-public' && ($_GET['studio'] ?? null) === 'worker-v1') {
            FiestaStudio::local()->receive($this->db, $method);
        }
        if($path==='/api/website-public/paytr-result'){
            FiestaPaytr::result($this->db);
        }
        if($path==='/api/website-public/paytr'||$path==='/api/website-public/paytr-card'){
            if($method!=='POST')Http::fail(405,'POST gerekli.');
            if($path==='/api/website-public/paytr')FiestaPaytr::callback($this->db,$_POST);
            FiestaPaytr::page($this->db,$_POST);
        }

        if($path==='/api/website-public'&&$method==='POST'){
            $key=$_GET['site']??'';
            if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Site bulunamadı.');
            $row=$this->db->one('SELECT company_id,published_payload FROM website_projects WHERE project_key=?',[$key]);
            if(!$row||!$row['published_payload'])Http::fail(404,'Site bulunamadı.');
            $input=Http::body(10000);
            $window=in_array($input['kind']??null,WebsiteAudience::FORMS,true)?900:10;
            $this->security->consumeAttempt(hash('sha256','site-event:'.$window.':'.$key.':'.($_SERVER['REMOTE_ADDR']??'').':'.intdiv(time(),$window)));
            $site=json_decode($row['published_payload'],true,32,JSON_THROW_ON_ERROR);
            $audience=new WebsiteAudience((int)$row['company_id'],$key);
            if(($input['channel']??null)==='product-inquiry'){
                $available=function(array $product)use($key):bool{
                    $data=$this->stockFlags(['key'=>$key,'company'=>4,'site'=>['catalog'=>[$product]]]);
                    return ($data['stockFlags'][$product['key']]??true)!==false;
                };
                $notify=static function(string $to,string $subject,string $message):bool{
                    require_once __DIR__.'/MailTransport.php';
                    $mail=PortalConfiguration::load(dirname(__DIR__).'/config.php')['mail']??[];
                    if(($mail['enabled']??false)!==true||!filter_var($mail['from']??'',FILTER_VALIDATE_EMAIL))return false;
                    $transport=new MailTransport($mail);
                    return $transport->ready()&&$transport->send($to,$subject,$message);
                };
                Http::json($audience->productInquiry($site,$input,$available,$notify));
            }


            if(($input['kind']??null)==='dealerLogin'){
                $tier=$audience->authorizeDealer($site,$input['code']??null);
                if(!$tier)Http::fail(403,'Bayi erişimi doğrulanamadı.');
                Http::json(['received'=>true,'tier'=>$tier,'home'=>$site['modules']['dealerHome']??[],'menu'=>$site['modules']['dealerMenu']??[]]);
            }
            Http::json($audience->receive($site,$input));
        }
        if($path==='/api/website-public/orders'){
            if($method!=='POST')Http::fail(405,'Bu site işlemi desteklenmiyor.');
            if(!WebsiteSchema::ordersReady($this->db))Http::fail(503,'Site siparişleri henüz hazır değil.');
            $key=$_GET['site']??'';
            if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Yayımlanmış site bulunamadı.');
            if(!$this->db->one('SELECT project_key FROM website_projects WHERE project_key=?',[$key]))Http::fail(404,'Yayımlanmış site bulunamadı.');
            if(($_GET['quote']??null)==='1'){
                $this->security->consumeAttempt(hash('sha256','website-quote:'.$key.':'.($_SERVER['REMOTE_ADDR']??'unknown').':'.intdiv(time(),30)));
                Http::json(WebsiteOrders::local($this->db)->quote($key,Http::body(18000)));
            }
            try{$this->security->consumeAttempt(hash('sha256','website-order:'.$key.':'.($_SERVER['REMOTE_ADDR']??'unknown')));}
            catch(HttpError $error){if($error->getCode()!==429)throw $error;header('Retry-After: 900');Http::fail(429,'Çok fazla sipariş denemesi yapıldı. 15 dakika sonra tekrar deneyin.');}
            Http::json(WebsiteOrders::local($this->db)->place($key,Http::body(18000)),201);
        }
        if(!in_array($path,['/api/website-public','/api/website-public/media'],true))return;
        if($method!=='GET')Http::fail(405,'Bu site işlemi desteklenmiyor.');if(!WebsiteSchema::ready($this->db))Http::fail(404,'Site bulunamadı.');
        $key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');$data=(new WebsiteProjects($this->db))->publicData($key);
        if($path==='/api/website-public/media')(new WebsiteMedia($this->db))->show($key,(string)($_GET['key']??''),$data['site']);
        Http::json($this->stockFlags($data));
    }
    public function handle(string $path,string $method,array $user):void
    {
        if(!in_array($path,['/api/websites','/api/websites/media','/api/websites/publish','/api/websites/unpublish','/api/websites/domain','/api/websites/domain-verify','/api/websites/export','/api/websites/orders'],true))return;
        $company=$this->security->company($user,$_GET['company']??null);
        $panel=($user['websitePanel']??false)===true&&$user['role']==='client'&&($user['websiteSessionCompany']??null)===$company;
        $workspacePath=in_array($path,['/api/websites','/api/websites/media','/api/websites/orders'],true);
        if(!$panel&&(!$workspacePath||!WebsitePortalAvailability::adminWorkspace($this->db,$company,$user))){
            WebsitePortalAvailability::requireManagement($company,$user);
        }
        if(WebsiteSession::required($company)&&($user['websiteSessionCompany']??null)!==$company){
            $workspaceRead=$method==='GET'&&(($path==='/api/websites'&&!isset($_GET['site']))||($path==='/api/websites/orders'&&!isset($_GET['order'])));
            if(!$workspaceRead)Http::fail(401,'Siteye özel hesabınızla giriş yapın.');
        }
        if(!$panel&&($user['websiteSessionCompany']??null)===$company&&$user['role']==='client'){
            $projectRead=$path==='/api/websites'&&in_array($method,['GET','PUT'],true);
            if(!$projectRead&&!in_array($path,['/api/websites/media','/api/websites/orders'],true)){
                Http::fail(403,'Bu işlem Omnigo yönetimine ayrılmıştır.');
            }
        }
        WebsiteAccess::require($this->db,$user,$company);$projects=new WebsiteProjects($this->db);$key=$_GET['site']??'';if(!is_string($key))Http::fail(404,'Site bulunamadı.');
        if($path==='/api/websites'&&$key===''){
            if($method==='GET'){
                $items=$projects->listing($company);
                if(!$panel)foreach($items as &$item)$item['sharedStock']=WebsiteOrderStock::enabled($item['key']);
                unset($item);
                Http::json(['items'=>$items]);
            }
            if($method==='POST')Http::json($projects->create($company,$user),201);
        }
        $projectRow=$projects->row($company,$key);
        if($path==='/api/websites'&&isset($_GET['catalogEdit'])){
            if(!$panel||!FiestaWebOrders::matches($company,$key)||$method!=='PATCH'||$_GET['catalogEdit']!=='1'
                ||($user['websiteLevel']??'manager')!=='manager'||isset($user['websiteMemberId']))Http::fail(403,'Fiesta ana mağaza oturumu gerekli.');
            $config=PortalConfiguration::load(dirname(__DIR__).'/config.php');
            if(!empty($config['store_review']))Http::fail(403,'Canlı düzenleme kapalı.');
            $this->security->consumeAttempt(hash('sha256','fiesta-card:'.$company.':'.$user['id'].':'.intdiv(time(),60)));
            $in=Http::body(2048);
            try{
                $result=FiestaDepotCatalog::edit($this->db,$user,$in);
                $projects->audit($company,$user,'Paraşüt · '.$in['ref'].' · '.$in['field'].' · '.($in['depot']??''),$key);
            }catch(CommerceFailure $e){Http::fail(409,$e->getMessage());}
            catch(\Throwable){Http::fail(503,'Yeniden denemeden önce Paraşüt kartını kontrol edin.');}
            Http::json($result);
        }

        if($path==='/api/websites'&&isset($_GET['desk'])){
            if(!$panel&&$user['role']!=='admin')Http::fail(403,'Mağaza yönetim hesabı gerekiyor.');
            if($_GET['desk']==='paytrSetup'){
                if(!$panel)Http::fail(403,'Mağaza oturumu gerekli.');
                $result=$this->paytrSetup($company,$key,$method);
                if($method==='PATCH')$projects->audit($company,$user,'PayTR bağlantı kontrolü',$key);
                Http::json($result);
            }
            if(is_string($_GET['desk'])&&str_starts_with($_GET['desk'],'service')){
                $result=$this->serviceDraft($company,$key,substr($_GET['desk'],7),$method,$projectRow);
                if($method==='PATCH')$projects->audit($company,$user,'Web hizmet taslağı kaydedildi · '.$result['spec'][0],$key);
                Http::json($result);
            }
            if($method==='PATCH'&&$_GET['desk']==='customersSheet'){
                $body=Http::body(1000000);
                if(!is_array($body['rows']??null))Http::fail(400,'Müşteri satırları gerekli.');
                $result=(new WebsiteAudience($company,$key))->importContacts($body['rows']);
                $projects->audit($company,$user,'Web müşteri listesi güncellendi',$key);
                Http::json($result);
            }
            if($method==='POST'&&in_array($_GET['desk'],['orderEntry','previewOrder'],true)){
                $order=[...Http::body(18000),'source'=>'Web yönetimi'];
                $service=WebsiteOrders::local($this->db);
                if($_GET['desk']==='previewOrder')Http::json($service->quote($key,$order));
                $receipt=$service->place($key,$order);
                $projects->audit($company,$user,'Panel siparişi oluşturuldu',$key);
                Http::json($receipt,201);
            }
            if($method==='PATCH'&&$_GET['desk']==='inbox'){
                $live=json_decode($projectRow['published_payload']??'{}',true,32,JSON_THROW_ON_ERROR);
                $saved=(new WebsiteAudience($company,$key))->moderate(Http::body(1024),array_column($live['modules']['dealerGroups']??[],'name'));
                $projects->audit($company,$user,'Site form kaydı işlendi',$key);
                Http::json($saved);
            }
            if($method!=='GET'||!is_string($_GET['desk']))Http::fail(400,'Site işlemini seçin.');
            Http::json((new WebsiteDesk($this->db))->read($company,$key,$_GET['desk'],$user));
        }
        if($path==='/api/websites/orders'){
            if(!WebsiteSchema::ordersReady($this->db))Http::fail(503,'Site siparişleri henüz hazır değil.');
            $orders=WebsiteOrders::local($this->db);
            $order=$_GET['order']??'';
            if(!is_string($order))Http::fail(404,'Site siparişi bulunamadı.');
            if($method==='GET'){
                if($order!=='')Http::json($orders->detail($company,$key,$order));
                if(($_GET['summary']??null)==='dashboard')Http::json($orders->dashboard($key));
                if(isset($_GET['breakdown'])){
                    if(!$panel&&($user['websiteSessionCompany']??null)!==$company)Http::fail(403,'Site oturumu gerekiyor.');
                    $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
                    if(!is_string($_GET['breakdown'])||$page===false)Http::fail(400,'Rapor ve sayfa seçin.');
                    Http::json($orders->breakdown($company,$key,$_GET['breakdown'],$page));
                }
                if(($_GET['summary']??null)==='1')Http::json($orders->report($key));
                $page=filter_var($_GET['page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
                if($page===false)Http::fail(400,'Sayfa numarasını kontrol edin.');
                Http::json($orders->listing($key,$page,($_GET['view']??null)==='returns',TablePageSize::resolve($_GET['pageSize']??null,25),$_GET,$company));
            }
            if($method==='PATCH'){
                $input=Http::body(2048);
                if(isset($input['document'])){
                    if(!$panel&&$user['role']!=='admin')Http::fail(403,'Mağaza yönetim hesabı gerekiyor.');
                    if($input['document']==='parasut'){
                        if(!FiestaWebOrders::matches($company,$key))Http::fail(403,'Bu mağazada Paraşüt kullanılamaz.');
                        $this->security->consumeAttempt(hash('sha256','web-parasut:'.$company.':'.$user['id'].':'.intdiv(time(),60)));
                        $config=PortalConfiguration::load(dirname(__DIR__).'/config.php');
                        if(!empty($config['store_review']))Http::fail(403,'Bu ortamda canlı fatura bağlantısı kapalı.');
                        $cipher=new DeliveryCipher($config['commerce']['key_path']??dirname(__DIR__).'/storage/backup.key');
                        $check=new ParasutConnectionCheck($this->db,$cipher,new CommerceTransport());
                        Http::json($orders->linkParasut($company,$key,$order,$input['parasutId']??null,$user,$check));
                    }
                    Http::json($orders->recordDocument($company,$key,$order,$input,$user));
                }
                if(isset($input['stage']))Http::json($orders->advance($company,$key,$order,$input,$user));
                Http::json($orders->update($company,$key,$order,$input['status']??null,$user,$input['reason']??''));
            }
            Http::fail(405,'Bu site işlemi desteklenmiyor.');
        }
        if($path==='/api/websites/export'&&$method==='GET')(new WebsiteExport($this->db))->download($key);
        if($path==='/api/websites'){
            if($method==='GET'){
                $result=$this->stockFlags($projects->read($company,$key));
                if(FiestaWebOrders::matches($company,$key)){
                    $result+=FiestaParasutInventory::local()->management($company,$key,$user,$this->db);
                }elseif(($panel&&!isset($user['websiteMemberId']))||$user['role']==='admin'){
                    // Management-only projections stay outside the editable and published site payloads.
                    $result['sharedCatalog']=WebsiteSharedCatalog::read($this->db,$company);
                }
                header('Cache-Control: private, no-store');
                Http::json($result);
            }
            if($method==='PUT')Http::json($projects->save($company,$key,Http::body(4194304),$user));
        }
        if($path==='/api/websites/media'){
            if($method==='POST')Http::json((new WebsiteMedia($this->db))->upload($key,Http::body(7000000)),201);
            if($method==='GET')(new WebsiteMedia($this->db))->show($key,(string)($_GET['key']??''));
        }
        if(in_array($path,['/api/websites/publish','/api/websites/unpublish'],true)&&$method==='POST')Http::json($projects->publish($company,$key,Http::body(),$user,$path==='/api/websites/publish'));
        $domains=new WebsiteDomains($this->db);if($path==='/api/websites/domain'){if($method==='GET')Http::json($domains->read($company,$key));if($method==='PUT')Http::json($domains->save($company,$key,Http::body()));}
        if($path==='/api/websites/domain-verify'&&$method==='POST')Http::json($domains->verify($company,$key));
        Http::fail(405,'Bu site işlemi desteklenmiyor.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteDomains
{
    public static function hostname(mixed $value):string
    {
        if(!is_string($value))Http::fail(400,'Alan adını kontrol edin.');$host=strtolower(trim($value));
        if(strlen($host)>253||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)||preg_match('/\.(?:local|localhost|internal|test|invalid)$/D',$host)||str_ends_with($host,'.omnigoglobal.com')||$host==='omnigoglobal.com')Http::fail(400,'Yalnız size ait alan adını, https:// ve yol olmadan girin.');return $host;
    }
    public function __construct(private Database $db){}
    public function read(int $company,string $key):array
    {
        $r=(new WebsiteProjects($this->db))->row($company,$key);
        if(class_exists(WebsiteOwnerOperations::class)){
            $url=WebsiteDomainLogin::loginUrl($this->db,$company);
            $bound=$url&&$r['domain']===parse_url($url,PHP_URL_HOST);
            return ['hostname'=>$r['domain']??'','txtName'=>'','txtValue'=>'','target'=>'Omnigo uygulama sahibi','verified'=>(bool)$bound,
                'status'=>$bound?'Mağaza bağlantısı tanımlı.':'Alan adı ayarlarını Omnigo uygulama sahibi yönetir.'];
        }
        return ['hostname'=>$r['domain']??'','txtName'=>'_omnigo.'.($r['domain']?:'alanadiniz.com'),'txtValue'=>'omnigo-site='.$r['domain_token'],'target'=>'Alan adına özel barındırma ve HTTPS kurulumu tamamlanınca bildirilecek.','verified'=>false,'status'=>$r['domain']?'Önce TXT kaydı ile sahipliği doğrulayın. Mevcut sitenizin yönlendirmesini henüz değiştirmeyin.':'Alan adı seçilmedi'];
    }
    public function save(int $company,string $key,array $input):array
    {
        if(class_exists(WebsiteOwnerOperations::class))Http::fail(403,'Alan adı kurulumunu yalnız uygulama sahibi Web erişimi bölümünden yapabilir.');
        $host=self::hostname($input['hostname']??null);(new WebsiteProjects($this->db))->row($company,$key);
        $other=$this->db->one('SELECT project_key FROM website_projects WHERE domain=?',[$host]);if($other&&$other['project_key']!==$key)Http::fail(409,'Bu alan adı başka bir siteye bağlı.');
        $this->db->run('UPDATE website_projects SET domain=? WHERE company_id=? AND project_key=?',[$host,$company,$key]);return $this->read($company,$key);
    }
    public function verify(int $company,string $key):array
    {
        if(class_exists(WebsiteOwnerOperations::class))Http::fail(403,'Alan adını yalnız uygulama sahibi doğrulayabilir.');
        $r=$this->read($company,$key);if($r['hostname']==='')Http::fail(400,'Önce alan adını kaydedin.');$records=@dns_get_record($r['txtName'],DNS_TXT)?:[];
        $r['verified']=count(array_filter($records,static fn($row)=>hash_equals($r['txtValue'],(string)($row['txt']??''))))>0;
        $r['status']=$r['verified']?'Sahiplik doğrulandı; alan adı ve HTTPS kurulumu bekleniyor':'TXT kaydı henüz doğrulanamadı. DNS yayılımından sonra yeniden deneyin.';return $r;
    }
}

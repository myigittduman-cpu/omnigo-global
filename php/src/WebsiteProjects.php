<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteProjects
{
    public function __construct(private Database $db){}
    private function guardFiestaCatalog(int $company,string $key,array $site,string $prior):void
    {
        if(!FiestaWebOrders::matches($company,$key))return;
        $source=FiestaParasutInventory::local();
        if(!$source->enabled($company)){
            if(FiestaParasutCards::protectedStock($this->db,$company))Http::fail(503,'Paraşüt Ana Depo kaydı bekleniyor.');
            return;
        }
        $snap=$source->snapshot();
        if(empty($snap['multi'])||!FiestaParasutInventory::current($snap,time()))Http::fail(503,'Paraşüt Ana Depo güncelleniyor.');
        $basis=$site;
        $stored=array_column(json_decode($prior,true,32,JSON_THROW_ON_ERROR)['catalog'],null,'key');
        foreach($basis['catalog'] as $i=>$row)$basis['catalog'][$i]['priceCents']=$stored[$row['key']]['priceCents']??0;
        $mirror=FiestaDepotCatalog::web($basis,$snap,FiestaWebPrice::overrides($this->db,true));
        if($site['catalog']!=$mirror['catalog']||$site['products']!=$mirror['products'])
            Http::fail(409,'Ürün adı, kod ve fiyat güncellemelerini Ürünler ve depolar bölümünde yapın.');
    }

    public function row(int $company,string $key):array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Site bulunamadı.');
        return $this->db->one('SELECT * FROM website_projects WHERE company_id=? AND project_key=?',[$company,$key])??Http::fail(404,'Site bulunamadı.');
    }
    public function listing(int $company):array
    {
        return array_map(static function($r){$s=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);return ['key'=>$r['project_key'],'brand'=>$s['brand']?:'İsimsiz site','version'=>(int)$r['version'],'publishedVersion'=>$r['published_version']===null?null:(int)$r['published_version'],'updated'=>$r['updated'],'domain'=>$r['domain']];},$this->db->all('SELECT * FROM website_projects WHERE company_id=? ORDER BY created DESC',[$company]));
    }
    public function create(int $company,array $actor):array
    {
        return $this->db->transaction(function()use($company,$actor){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            if((int)$this->db->one('SELECT COUNT(*) total FROM website_projects WHERE company_id=?',[$company])['total']>=20)Http::fail(400,'Bir müşteri için en fazla 20 site taslağı oluşturabilirsiniz.');
            $key=bin2hex(random_bytes(16));$now=gmdate('c');
            $this->db->run('INSERT INTO website_projects(project_key,company_id,payload,domain_token,created,updated) VALUES(?,?,?,?,?,?)',[$key,$company,json_encode(WebsiteModel::blank(),JSON_THROW_ON_ERROR),bin2hex(random_bytes(24)),$now,$now]);
            $this->audit($company,$actor,'Boş web sitesi oluşturuldu',$key);return $this->read($company,$key);
        });
    }
    public function read(int $company,string $key):array
    {
        $r=$this->row($company,$key);$site=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
        return ['key'=>$key,'company'=>$company,'site'=>$site,'version'=>(int)$r['version'],'publishedVersion'=>$r['published_version']===null?null:(int)$r['published_version'],'domain'=>$r['domain'],'domainToken'=>$r['domain_token'],'updated'=>$r['updated'],'media'=>(new WebsiteMedia($this->db))->urls($key,$site,false),'publicUrl'=>'/website.html?site='.$key];
    }
    public function save(int $company,string $key,array $input,array $actor):array
    {
        $fiesta=$company===4&&$key===FiestaWebOrders::PROJECT;
        $site=WebsiteModel::validate($input['site']??null,$fiesta);
        return $this->db->transaction(function()use($company,$key,$input,$site,$actor){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);$r=$this->row($company,$key);
            if(!is_int($input['version']??null)||$input['version']!==(int)$r['version'])Http::fail(409,'Site başka bir oturumda değişti. Yeniden açıp değişikliklerinizi karşılaştırın.');
            if(!isset($site['modules'])){
                $stored=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
                if(isset($stored['modules']))$site['modules']=WebsiteModules::validate($stored['modules'],$site);
            }
            if(empty($actor['websitePanel'])&&($actor['websiteSessionCompany']??null)===$company&&$actor['role']==='client'){
                $old=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);
                if(isset($old['modules']))$site['modules']=WebsiteModules::validate($old['modules'],$site);
                else unset($site['modules']);
                if(array_key_exists('checkout',$old))$site['checkout']=$old['checkout'];
                else unset($site['checkout']);
                if(array_key_exists('paymentMethods',$old['shop']))$site['shop']['paymentMethods']=$old['shop']['paymentMethods'];
                else unset($site['shop']['paymentMethods']);
            }
            $this->guardFiestaCatalog($company,$key,$site,$r['payload']);
            (new WebsiteMedia($this->db))->urls($key,$site,false,true);
            $this->db->run('UPDATE website_projects SET payload=?,version=version+1,updated=? WHERE company_id=? AND project_key=?',[json_encode($site,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),gmdate('c'),$company,$key]);
            $this->audit($company,$actor,'Web sitesi taslağı kaydedildi',$key);return $this->read($company,$key);
        });
    }
    public function publish(int $company,string $key,array $input,array $actor,bool $publish=true):array
    {
        return $this->db->transaction(function()use($company,$key,$input,$actor,$publish){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);$r=$this->row($company,$key);
            if(($input['version']??null)!==(int)$r['version'])Http::fail(409,'Yayımlamadan önce güncel taslağı kaydedin.');
            $site=json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR);if($publish){$this->guardFiestaCatalog($company,$key,$site,$r['payload']);WebsiteModel::publishable($site,$key);(new WebsiteMedia($this->db))->urls($key,$site,false,true);if((WebsiteCheckout::methods($site)||!empty($site['shop']['paymentMethods']['paytr']))&&!WebsiteSchema::ordersReady($this->db))Http::fail(503,'Site siparişleri henüz hazır değil.');}
            $this->db->run('UPDATE website_projects SET published_payload=?,published_version=?,updated=? WHERE company_id=? AND project_key=?',[$publish?$r['payload']:null,$publish?$r['version']:null,gmdate('c'),$company,$key]);
            $this->audit($company,$actor,$publish?'Web sitesi yayımlandı':'Web sitesi yayından kaldırıldı',$key);return $this->read($company,$key);
        });
    }
    public function publicData(string $key):array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$key))Http::fail(404,'Yayımlanmış site bulunamadı.');
        $r=$this->db->one('SELECT company_id,published_payload,published_version FROM website_projects WHERE project_key=?',[$key]);if(!$r||$r['published_payload']===null)Http::fail(404,'Yayımlanmış site bulunamadı.');
        $site=json_decode($r['published_payload'],true,32,JSON_THROW_ON_ERROR);
        $methods=[];
        if(WebsiteSchema::ordersReady($this->db)){
            require_once __DIR__.'/WebsiteOrders.php';
            $methods=FiestaPaytr::methods($key,$site);
        }
        if(!empty($site['modules']['reviews'])&&empty($site['modules']['maintenance'])){
            try{$site['approvedReviews']=(new WebsiteAudience((int)$r['company_id'],$key))->approved();}
            catch(HttpError $e){error_log('Website reviews unavailable');}
        }
        if(!empty($site['modules']['coupons']))$site['hasCoupons']=true;
        unset($site['modules']['dealerPrices'],$site['modules']['coupons'],$site['modules']['returnReasons'],$site['modules']['dealerGroups'],$site['modules']['priceTypes'],$site['modules']['dealerHome'],$site['modules']['dealerMenu']);
        if(!empty($site['modules']['maintenance'])){
            $notice=$site['modules']['maintenance'];
            $brand=$site['brand'];
            $site=WebsiteModel::blank();
            $site['brand']=$brand;
            $site['modules']=['maintenance'=>$notice];
            $methods=[];
        }
        if(!$methods)unset($site['checkout']);
        else unset($site['checkout']['accountName'],$site['checkout']['iban']);
        return ['key'=>$key,'site'=>$site,'checkoutMethods'=>$methods,'version'=>(int)$r['published_version'],'media'=>(new WebsiteMedia($this->db))->urls($key,$site,true)];
    }
    public function audit(int $company,array $actor,string $action,string $key):void
    {
        $this->db->run('INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,?,?,?)',[$actor['id'],$company,$action,json_encode(['site'=>$key]),gmdate('c')]);
    }
}

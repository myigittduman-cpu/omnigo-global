<?php
declare(strict_types=1);
namespace Omnigo;

final class WebsiteOrderStock
{
    public function __construct(private Database $db){}

    public static function enabled(string $project):bool
    {
        $projects=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_STOCK_PROJECTS','stockProjects');
        return $project!==''&&in_array($project,array_map('trim',explode(',',$projects)),true);
    }

    public function reserve(int $company,string $order,array $lines,string $project=''):array
    {
        if($project===FiestaWebOrders::PROJECT&&FiestaParasutCards::trial($company))Http::fail(409,'Geçici olarak satışa kapalı.');
        $this->lockCompany($company);
        $bundles=$this->bundles($project);
        $quantities=[];
        foreach($lines as $line){
            $sku=trim($line['sku']);
            $components=$bundles[$sku]??[$sku];
            $cards=[];
            foreach($components as $component){
                $key=$this->resolveCard($company,$component);
                if(isset($cards[$key]))Http::fail(409,'Set bileşenleri aynı Stok Kartı’na bağlanmış.');
                $cards[$key]=true;
                $quantities[$key]=($quantities[$key]??0)+$line['quantity'];
            }
        }
        ksort($quantities);
        foreach($quantities as $key=>$quantity)$this->move($company,$order,$key,-$quantity,null);
        return $quantities;
    }

    private function bundles(string $project):array
    {
        if($project==='')return [];
        $raw=WebsiteDeploymentSettings::value('OMNIGO_WEBSITE_STOCK_BUNDLES','stockBundles');
        if($raw==='')return [];
        $all=json_decode($raw,true,16);
        if(!is_array($all))Http::fail(503,'Web sitesi set eşleştirmeleri okunamadı.');
        $bundles=$all[$project]??[];
        if(!is_array($bundles))Http::fail(503,'Web sitesi set eşleştirmeleri geçersiz.');
        foreach($bundles as $sku=>$components){
            if(!is_array($components)||!array_is_list($components)||count($components)<2||count($components)>20){
                Http::fail(503,'Web sitesi setinin bileşenleri geçersiz.');
            }
            foreach($components as $component)if(!is_string($component)||trim($component)===''||
                $component===(string)$sku||isset($bundles[$component])){
                Http::fail(503,'Web sitesi seti doğrudan Stok Kartlarıyla eşleştirilmelidir.');
            }
        }
        return $bundles;
    }

    private function resolveCard(int $company,string $sku):string
    {
        $keys=[];
        if($sku!==''){
            foreach($this->db->all('SELECT product_key,sku FROM inventory_products WHERE company_id=? AND sku=?',[$company,$sku]) as $row){
                if($row['sku']!==$sku)continue;
                $key=InventoryStockCard::primaryKey($this->db,$company,$row['product_key']);
                if(!(new InventoryVisibility($this->db))->removed($company,$key))$keys[$key]=true;
            }
        }
        if(count($keys)!==1)Http::fail(409,'Sepetteki bir ürün için tek bir Stok Kartı eşleşmesi doğrulanamadı.');
        return array_key_first($keys);
    }

    public function release(int $company,string $order,array $quantities,int $actor,string $status):void
    {
        $this->lockCompany($company);
        foreach($quantities as $key=>$quantity){
            $primary=InventoryStockCard::primaryKey($this->db,$company,$key);
            $this->move($company,$order,$primary,$quantity,$actor,$key,$status==='cancelled'?'website_cancel':'website_return');
        }
    }

    private function lockCompany(int $company):void
    {
        $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
        if((new InventorySettings($this->db))->preferences($company)['mode']!=='horoz'){
            Http::fail(409,'Web siparişi için ortak Stok Kartı takibi etkin olmalıdır.');
        }
    }

    private function move(int $company,string $order,string $key,int $delta,?int $actor,?string $originalKey=null,string $kind='website_sale'):void
    {
        if(!$this->db->one('SELECT product_key FROM inventory_products WHERE company_id=? AND product_key=?'.$this->db->lock(),[$company,$key])){
            Http::fail(409,'Siparişin Stok Kartı bulunamadı.');
        }
        $sources=(new InventorySourceStock($this->db))->forKeys($company,[$key])[$key]??[];
        $manual=$this->db->one('SELECT * FROM inventory_shared_stock WHERE company_id=? AND product_key=?'.$this->db->lock(),[$company,$key]);
        $stock=InventorySharedStock::calculate($sources,$manual??[]);
        $quantity=$delta<0?$stock['verifiedTotalQuantity']:$stock['quantity'];
        if($delta<0&&($quantity===null||$quantity<-$delta))Http::fail(409,'Sepetteki bir ürün için yeterli doğrulanmış stok bulunamadı.');
        $next=$quantity===null?null:$quantity+$delta;
        $adjustment=(int)($manual['adjustment']??0)+$delta;
        if(abs($adjustment)>1000000000||($next!==null&&abs($next)>1000000000))Http::fail(409,'Stok miktarı izin verilen aralığın dışında.');
        if($manual)$this->db->run('UPDATE inventory_shared_stock SET adjustment=? WHERE company_id=? AND product_key=?',[$adjustment,$company,$key]);
        else $this->db->run('INSERT INTO inventory_shared_stock(company_id,product_key,adjustment) VALUES(?,?,?)',[$company,$key,$adjustment]);
        $event=hash('sha256',implode(':',[$kind,$order,$originalKey??$key]));
        $reference='OG-'.strtoupper($order);
        $note=$delta<0?'Web siparişi stok çıkışı '.$reference:'Web siparişi stok geri girişi '.$reference;
        $now=(new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        if($next===null)Http::fail(409,'Geri giriş için Stok Kartı miktarı henüz doğrulanamadı.');
        $this->db->run('INSERT INTO inventory_ledger(company_id,event_key,product_key,kind,delta,quantity_after,request_hash,actor_id,note,created) VALUES(?,?,?,?,?,?,?,?,?,?)',
            [$company,$event,$key,$kind,$delta,$next,$event,$actor,$note,$now]);
        $this->db->run('UPDATE inventory_products SET version=version+1,updated=? WHERE company_id=? AND product_key=?',[$now,$company,$key]);
    }
}

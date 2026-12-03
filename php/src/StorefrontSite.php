<?php
declare(strict_types=1);
namespace Omnigo;

/** Sadece yönetici taslağı ve deneme siparişleri; gerçek satış ve stok hareketi yoktur. */
final class StorefrontSite
{
    public function __construct(private Database $db){}
    private function row(int $company):?array
    {
        return $this->db->one('SELECT * FROM storefront_sites WHERE company_id=?',[$company]);
    }
    public function read(array $user,int $company):array
    {
        StorefrontPilot::require($this->db,$user,$company);$row=$this->row($company);
        $name=$this->db->one('SELECT name FROM companies WHERE id=?',[$company])['name'];
        $site=$row?json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR):StorefrontDesign::defaults($name);
        $site['images']??=['banner'=>null,'logo'=>null,'gallery'=>[]];
        $site['shop']=array_replace(StorefrontShopDesign::defaults(),$site['shop']??[]);
        $orders=$this->db->all('SELECT id,payload FROM storefront_test_orders WHERE company_id=? ORDER BY id DESC LIMIT 10',[$company]);
        $identity=array_intersect_key(CustomerBranding::read($this->db,$company,$user),array_flip(['id','name','hasLogo','brandingVersion']));
        return ['company'=>$identity,'version'=>(int)($row['version']??0),'site'=>$site,'media'=>(new StorefrontMedia($this->db))->urls($company,$site),
            'products'=>(new StorefrontCatalog($this->db))->selected($company,$site['products'],false),
            'updated'=>$row['updated']??null,'salesEnabled'=>false,
            'orders'=>array_map(static fn($r)=>['id'=>(int)$r['id'],...json_decode($r['payload'],true,32,JSON_THROW_ON_ERROR)],$orders)];
    }
    public function save(array $user,int $company,array $input):array
    {
        StorefrontPilot::require($this->db,$user,$company);
        if(!is_int($input['version']??null)||$input['version']<0)Http::fail(400,'Taslak sürümünü kontrol edin.');
        $site=StorefrontDesign::validate($input['site']??null);
        return $this->db->transaction(function()use($user,$company,$input,$site){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);$old=$this->row($company);
            if((int)($old['version']??0)!==$input['version'])Http::fail(409,'Taslak başka bir oturumda değişti. Yenileyip tekrar deneyin.');
            (new StorefrontCatalog($this->db))->selected($company,$site['products']);
            (new StorefrontMedia($this->db))->urls($company,$site,true);
            $payload=json_encode($site,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$now=gmdate('c');
            if($old)$this->db->run('UPDATE storefront_sites SET payload=?,version=version+1,updated=? WHERE company_id=?',[$payload,$now,$company]);
            else $this->db->run('INSERT INTO storefront_sites(company_id,payload,version,updated) VALUES(?,?,1,?)',[$company,$payload,$now]);
            $this->db->run('INSERT INTO audit(user_id,company_id,action,before_value,after_value,created) VALUES(?,?,?,?,?,?)',[$user['id'],$company,'E-Ticaret Sitesi pilot taslağı',$old['payload']??null,$payload,$now]);
            $saved=$this->read($user,$company);
            if($saved['version']!==$input['version']+1)Http::fail(503,'Taslak kaydı doğrulanamadı.');
            return $saved;
        });
    }
    public function order(array $user,int $company,array $input):array
    {
        StorefrontPilot::require($this->db,$user,$company);
        $request=$input['requestId']??null;$lines=$input['lines']??null;
        if(!is_string($request)||!preg_match('/^[a-f0-9]{32}$/D',$request)||!is_array($lines)||!array_is_list($lines)||!$lines||count($lines)>100)Http::fail(400,'Deneme sepetini kontrol edin.');
        $paymentMethod=$input['paymentMethod']??null;
        if($paymentMethod!==null&&!in_array($paymentMethod,['bankTransfer','cashOnDelivery'],true))Http::fail(400,'Ödeme yöntemini kontrol edin.');
        return $this->db->transaction(function()use($user,$company,$input,$request,$lines,$paymentMethod){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $site=$this->read($user,$company);
            $signature=[$input['version']??null,$lines];
            if($paymentMethod!==null)$signature[]=$paymentMethod;
            $hash=hash('sha256',json_encode($signature,JSON_THROW_ON_ERROR));
            foreach($this->db->all('SELECT id,payload FROM storefront_test_orders WHERE company_id=? AND request_id=?',[$company,$request]) as $row){
                $stored=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                if(($stored['requestId']??null)===$request){if(!hash_equals($stored['requestHash'],$hash))Http::fail(409,'Bu deneme kimliği başka bir sepet için kullanıldı.');return ['id'=>(int)$row['id'],...$stored,'replayed'=>true];}
            }
            if(($input['version']??null)!==$site['version'])Http::fail(409,'Site taslağı değişti. Önizlemeyi yeniden açın.');
            $enabled=array_keys(array_filter($site['site']['shop']['paymentMethods']??[],static fn($value)=>$value===true));
            if(($paymentMethod===null&&$enabled)||($paymentMethod!==null&&!in_array($paymentMethod,$enabled,true)))Http::fail(400,'Mağaza için açık bir ödeme yöntemi seçin.');
            $catalog=array_column($site['products'],null,'key');$items=[];$total=0;$seen=[];
            foreach($lines as $line){
                if(is_object($line))$line=get_object_vars($line);
                if(!is_array($line))Http::fail(400,'Deneme sepetini kontrol edin.');
                $key=$line['key']??null;$qty=$line['quantity']??null;
                if(!is_string($key)||!isset($catalog[$key])||empty($catalog[$key]['available'])||isset($seen[$key])||!is_int($qty)||$qty<1||$qty>99)Http::fail(400,'Deneme sepetindeki ürün ve adetleri kontrol edin.');
                $seen[$key]=true;$item=$catalog[$key];$subtotal=$item['priceCents']*$qty;$total+=$subtotal;
                $items[]=['sku'=>$item['sku'],'title'=>$item['title'],'quantity'=>$qty,'unitPriceCents'=>$item['priceCents'],'totalCents'=>$subtotal];
            }
            $order=['requestId'=>$request,'requestHash'=>$hash,'created'=>gmdate('c'),'status'=>'test','lines'=>$items,'totalCents'=>$total,'paymentCollected'=>false,'stockChanged'=>false];
            if($paymentMethod!==null)$order['paymentMethod']=$paymentMethod;
            $this->db->run('INSERT INTO storefront_test_orders(company_id,request_id,request_hash,payload,created) VALUES(?,?,?,?,?)',[$company,$request,$hash,json_encode($order,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$order['created']]);
            $id=$this->db->insertId();
            $this->db->run('INSERT INTO audit(user_id,company_id,action,after_value,created) VALUES(?,?,?,?,?)',[$user['id'],$company,'E-Ticaret Sitesi deneme siparişi',json_encode(['id'=>$id,'totalCents'=>$total]),$order['created']]);
            return ['id'=>$id,...$order,'replayed'=>false];
        });
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

final class TrendyolCargo
{
    public function __construct(private Database $db,private DeliveryCipher $cipher,private IntegrationVault $vault,
        private TrendyolCargoClient $client){}

    public function run(array $user,int $company,array $input,bool $write=false,bool $print=false):array
    {
        if(!$print||$write)Security::admin($user);
        if($write&&$print)Http::fail(405,'Baskı kontrolü yalnızca okunabilir.');
        if(!empty($user['demo'])||!empty($user['reviewEnvironment'])||!empty($user['websiteOnly']))Http::fail(403,'Bu hesapta işlem yapılamaz.');
        ShipmentAccess::company($user,$company);
        MarketplaceVisibility::requireVisible('Trendyol');
        $number=$input['orderNumber']??null;$package=$input['packageId']??null;
        if(!is_string($number)||!preg_match('/^[1-9][0-9]{0,29}$/D',$number)
            ||!is_string($package)||!preg_match('/^[1-9][0-9]{0,18}$/D',$package))Http::fail(400,'Sipariş ve paket numarasını kontrol edin.');
        if($write&&(($input['confirm']??false)!==true||!is_string($input['cargoProvider']??null)||!is_string($input['version']??null)))
            Http::fail(400,'Kargo değişikliği onaylanmalıdır.');
        $managed=$this->managed($company);
        if($write&&!$managed)Http::fail(403,'Kargo yönetimi bu mağazada dış entegratöre aittir.');
        if($print)(new CustomerPermissions($this->db,$company))->require($user,'shipments','export');
        $config=$this->vault->get($company,'trendyol');
        if(empty($config['enabled'])||empty($config['revision'])||empty($config['apiKey'])||empty($config['apiSecret'])||empty($config['supplierId']))
            Http::fail(409,'Trendyol bağlantısı etkin değil.');
        $row=$this->db->one("SELECT * FROM delivery_orders WHERE company_id=? AND provider='Trendyol' AND external_id=?",[$company,$number]);
        if(!$row)Http::fail(404,'Paket bulunamadı.');
        $delivery=(new DeliveryRepository($this->db,$this->cipher))->decode($row);
        if(($delivery['orderNumber']??'')!==$number)Http::fail(404,'Paket eşleşmedi.');
        $ids=[];$eligible=(bool)$row['active'];
        foreach($delivery['trendyolSourceItems']??[] as $id=>$unit){
            if(($unit['package']??'')!==$package)continue;
            $ids[]=(string)$id;
            if(($unit['product']['shippingState']??'')!=='pending')$eligible=false;
        }
        if(!$ids)Http::fail(404,'Paket siparişle eşleşmedi.');
        if($print)$this->requireShipment($company,$input['shipmentId']??null,$ids,$number);
        $key='tycargo:'.substr(hash('sha256',$config['supplierId'].':'.$package),0,50);
        $before=$this->lease($key);
        if($write&&$before['retryAfter'])Http::fail(429,'Bir paket için beş dakikada yalnız bir değişiklik yapılabilir.');
        $current=$this->client->read($config,$number,$package,$ids);
        $lease=$this->lease($key);
        $pending=$lease['target']!==null&&!self::confirmed($lease,$current);
        $identity=['orderNumber'=>$number,'packageId'=>$package];
        $summary=$identity+['carrier'=>$current['carrier'],'barcode'=>$pending?null:$current['barcode'],'pending'=>$pending];
        if($print)return $summary;
        $version=hash('sha256',json_encode([$company,$config['revision'],$number,$package,$row['version'],$current,$lease['version']],JSON_THROW_ON_ERROR));
        $allowed=$managed&&$eligible&&$current['open'];
        $choices=$allowed&&!$lease['retryAfter']?TrendyolCargoClient::choices($current['code']):[];
        if(!$write)return $summary+['version'=>$version,'choices'=>$choices,'retryAfter'=>$lease['retryAfter'],'canChangeTrendyolCargo'=>$allowed];
        if(!hash_equals($version,$input['version'])||!in_array($input['cargoProvider'],array_column($choices,'code'),true))
            Http::fail(409,'Kargo bilgisi değişmiş veya bu seçim geçersiz. Paketi yeniden kontrol edin.');
        $target=$input['cargoProvider'];
        $intent=['target'=>$target,'prior'=>hash('sha256',$current['barcode'])];
        $this->db->transaction(function()use($company,$config,$row,$key,$intent,$user,$lease){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $revision=$this->vault->get($company,'trendyol');
            $fresh=$this->db->one('SELECT version,active FROM delivery_orders WHERE company_id=? AND id=?'.$this->db->lock(),[$company,$row['id']]);
            if(!$this->managed($company)||$revision!==$config||empty($fresh['active'])||$fresh['version']!==$row['version'])
                Http::fail(409,'Mağaza bağlantısı veya paket değişti.');
            $now=$this->lease($key,true);
            if($now['retryAfter']||$now['version']!==$lease['version'])Http::fail(429,'Bu paket için değişiklik zaten başlatıldı.');
            $value=json_encode($intent,JSON_THROW_ON_ERROR);
            if($now['version'])$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$value,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$value,time()]);
            $this->db->run('INSERT INTO audit(user_id,company_id,action,record_id,before_value,after_value,created) VALUES(?,?,?,?,NULL,?,?)',
                [$user['id'],$company,'trendyol_cargo_request',$row['id'],$value,gmdate('c')]);
        });
        // The durable reservation precedes the network call. Never retry an uncertain write.
        try{$this->client->change($config,$package,$target);}
        catch(HttpError $error){
            if(in_array($error->getCode(),[422,429],true)){
                $this->db->run("UPDATE application_preferences SET preference_value='{}',version=version+1 WHERE preference_key=? AND version=?",[$key,$lease['version']+1]);
                throw $error;
            }
        }
        try{
            $after=$this->client->read($config,$number,$package,$ids);
            if(self::confirmed($intent,$after))return $identity+['confirmed'=>true,'pending'=>false,'carrier'=>$after['carrier'],'barcode'=>$after['barcode'],'retryAfter'=>300];
        }catch(HttpError){/* Keep the change pending until a later authoritative read. */}
        return $identity+['confirmed'=>false,'pending'=>true,'carrier'=>'','barcode'=>null,'retryAfter'=>300];
    }

    private static function confirmed(array $intent,array $current):bool
    {
        return $current['code']===$intent['target']&&$current['barcode']!==null
            &&!hash_equals($intent['prior'],hash('sha256',$current['barcode']));
    }

    private function lease(string $key,bool $lock=false):array
    {
        $row=$this->db->one('SELECT preference_value,updated,version FROM application_preferences WHERE preference_key=?'.($lock?$this->db->lock():''),[$key]);
        $intent=json_decode($row['preference_value']??'{}',true,8,JSON_THROW_ON_ERROR);
        return ['target'=>$intent['target']??null,'prior'=>$intent['prior']??'','version'=>(int)($row['version']??0),
            'retryAfter'=>max(0,(int)($row['updated']??0)+300-time())];
    }

    private function managed(int $company):bool
    {
        $row=$this->db->one('SELECT name FROM companies WHERE id=?',[$company]);
        return $row&&!CustomerPermissions::usesEntegra($this->db,$company,$row['name']);
    }

    private function requireShipment(int $company,mixed $id,array $ids,string $number):void
    {
        if(!is_string($id)||!ctype_digit($id))Http::fail(400,'Kargo fişi seçin.');
        [$where,$args]=CustomerCities::scope($this->db,$company,["company_id=? AND provider='Trendyol' AND id=? AND removed_at IS NULL",[$company,$id]]);
        $row=$this->db->one('SELECT * FROM shipment_entries WHERE '.$where,$args);
        if($row&&ShipmentCustomerVisibility::readable($row,$this->cipher->open($company,'shipment:'.$row['id'],$row['payload']),true,true)){
            foreach($ids as $unit)if(DeliveryFulfillment::key(['provider'=>'Trendyol','orderNumber'=>$number],['lineId'=>$unit])===$row['source_key'])return;
        }
        Http::fail(404,'Kargo fişi ve paket eşleşmedi.');
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Simulation inputs only. Quantities and current prices are never cached here. */
final class InventorySetDefinitions
{
    public function __construct(private Database $db){}

    private static function prefix(int $company):string
    {
        return 'inventory-set:'.$company.':';
    }

    public function listing(int $company,bool $costs,array $providers):array
    {
        $prefix=self::prefix($company);
        $items=[];
        $rows=$this->db->all('SELECT preference_key,preference_value,version FROM application_preferences WHERE preference_key LIKE ? ORDER BY updated DESC,preference_key',[$prefix.'%']);
        foreach($rows as $row){
            $id=substr($row['preference_key'],strlen($prefix));
            if(!preg_match('/^[a-f0-9]{24}$/D',$id))continue;
            $value=json_decode($row['preference_value'],true,8,JSON_THROW_ON_ERROR);
            $item=['id'=>$id,'version'=>(int)$row['version'],'sku'=>$value['sku'],'keys'=>$value['keys']];
            if($costs){
                $item['costPoints']=$value['costPoints'];
                $item['webCents']=$value['webCents'];
                $item['channelPoints']=array_intersect_key($value['channelPoints'],array_flip($providers));
            }
            $items[]=$item;
        }
        return $items;
    }

    public function save(int $company,array $user,array $input):array
    {
        Security::admin($user);
        $id=$input['id']??'';
        $version=$input['version']??null;
        if(!is_string($id)||($id!==''&&!preg_match('/^[a-f0-9]{24}$/D',$id))||!is_int($version)
            ||($id===''?$version!==0:$version<1))Http::fail(400,'Reçete sürümü geçersiz.');
        $sku=is_string($input['sku']??null)?trim($input['sku']):'';
        if($sku===''||mb_strlen($sku)>80||preg_match('/\p{C}/u',$sku))Http::fail(400,'1–80 karakterlik bir reçete adı girin.');
        $keys=$input['keys']??null;
        if(!is_array($keys)||!array_is_list($keys)||count($keys)<2||count($keys)>20)Http::fail(400,'2–20 farklı bileşen seçin.');
        foreach($keys as $key)if(!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key))Http::fail(400,'Kart anahtarı geçersiz.');
        if(count(array_unique($keys))!==count($keys))Http::fail(400,'Aynı bileşen iki kez eklenemez.');
        $webCents=$input['webCents']??null;
        if($webCents!==null&&(!is_int($webCents)||$webCents<=0||$webCents>100000000000))Http::fail(400,'Web referans tutarını kontrol edin.');
        $costPoints=$input['costPoints']??null;
        $channelPoints=$input['channelPoints']??null;
        if(!is_array($channelPoints))Http::fail(400,'Kanal oranlarını kontrol edin.');
        foreach([$costPoints,...array_values($channelPoints)] as $rate)if(!is_int($rate)||$rate<0||$rate>10000)Http::fail(400,'Oranlar %0–100 arasında olmalıdır.');
        $snapshot=(new InventoryMarketplaceStatus($this->db))->listing($company,['presence'=>'all','export'=>'xlsx']);
        if(array_diff($keys,array_column($snapshot['items'],'key')))Http::fail(400,'Seçili mağazaya bağlı bileşenleri kontrol edin.');
        $providers=array_flip(array_column($snapshot['providers'],'name'));
        if(array_diff_key($providers,$channelPoints)||array_diff_key($channelPoints,$providers))Http::fail(409,'Bağlı kanallar değişti. Analizi yenileyin.');
        $value=compact('sku','keys','costPoints','channelPoints','webCents');
        return TransactionRetry::run($this->db,function()use($company,$id,$version,$value){
            $this->db->one('SELECT id FROM companies WHERE id=?'.$this->db->lock(),[$company]);
            $key=self::prefix($company).($id!==''?$id:bin2hex(random_bytes(12)));
            $encoded=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            if($id===''){
                $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$encoded,time()]);
            }else{
                $changed=$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=? AND version=?',[$encoded,time(),$key,$version]);
                if($changed->rowCount()!==1)Http::fail(409,'Reçete değişti. Kayıtlı reçeteyi yeniden seçin.');
            }
            return ['company'=>$company,'id'=>substr($key,-24),'version'=>$version+1];
        });
    }
}

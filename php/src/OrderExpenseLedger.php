<?php
declare(strict_types=1);
namespace Omnigo;

/** Supplemental documents never rewrite the provider statement or its commission. */
final class OrderExpenseLedger
{
    public const TYPES=['late','cancel','return','service','other'];
    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    private static function key(int $company,string $provider,string $id):string
    {
        return 'exp:'.$company.':'.substr(hash('sha256',$provider."\0".$id),0,38);
    }

    public function save(array $user,int $company,array $data):array
    {
        Security::admin($user);
        $provider=Validation::choice($data['provider']??'',array_keys(OrderList::PROVIDERS));
        $kind=Validation::choice($data['kind']??'',self::TYPES);
        $date=Validation::date($data['date']??null);
        $doc=$data['document']??null;
        $id=$data['id']??null;
        $amount=$data['amount']??null;
        if(!is_string($doc)||!preg_match('~^[\pL\pN][\pL\pN./_-]{0,63}$~uD',$doc)
            ||!is_string($id)||$id===''||strlen($id)>720||!is_int($amount)||abs($amount)>1000000000||!$amount)
            Http::fail(422,'Belge numarasını ve tutarı kontrol edin.');
        MarketplaceVisibility::requireVisible(OrderList::PROVIDERS[$provider]);
        return $this->db->transaction(function()use($user,$company,$provider,$id,$date,$kind,$doc,$amount,$data){
            $order=$this->db->one('SELECT external_id FROM profitability_orders WHERE company_id=? AND provider=? AND external_id=?'.$this->db->lock(),[$company,$provider,$id]);
            if(!$order||$order['external_id']!==$id)Http::fail(404,'Sipariş bulunamadı.');
            $key=self::key($company,$provider,$id);
            $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.$this->db->lock(),[$key]);
            $version=(int)($row['version']??0);
            if(($data['version']??null)!==$version)Http::fail(409,'Belgeler değişti. Raporu yenileyin.');
            $items=$row?$this->cipher->open($company,$key,$row['preference_value']):[];
            foreach($items as $item)if($item['kind']===$kind&&strcasecmp($item['doc'],$doc)===0)
                Http::fail(409,'Bu belge aynı gider türünde kayıtlı.');
            $items[]=[...compact('date','kind','doc','amount'),'by'=>$user['id'],'at'=>time()];
            $sealed=$this->cipher->seal($company,$key,$items);
            if($row)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$sealed,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$sealed,time()]);
            return ['version'=>$version+1];
        });
    }

    public function report(int $company,string $scope,array $args,array $orders,bool $admin):array
    {
        $summary=array_fill_keys(self::TYPES,0);
        $page=[];
        foreach($orders as $i=>$order)$page[self::key($company,$order['provider'],$order['external_id'])]=$i;
        $details=[];
        if(!($this->db->mysql()?$this->db->one("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='application_preferences'"):$this->db->one("SELECT name FROM sqlite_master WHERE type='table' AND name='application_preferences'")))
            return compact('summary','details');
        $saved=[];
        foreach($this->db->all('SELECT preference_key,preference_value,version FROM application_preferences WHERE preference_key LIKE ?', ['exp:'.$company.':%']) as $row)$saved[$row['preference_key']]=$row;
        if(!$saved)return compact('summary','details');
        foreach($this->db->all('SELECT provider,external_id FROM profitability_orders WHERE '.$scope,$args) as $entry){
            $key=self::key($company,$entry['provider'],$entry['external_id']);
            if(!isset($saved[$key]))continue;
            $row=$saved[$key];
            foreach($this->cipher->open($company,$key,$row['preference_value']) as $item){
                $summary[$item['kind']]+=$item['amount'];
                if(isset($page[$key]))$details[$page[$key]][]=array_intersect_key($item,array_flip($admin?['date','kind','doc','amount']:['date','kind','amount']));
            }
        }
        return compact('summary','details');
    }
}

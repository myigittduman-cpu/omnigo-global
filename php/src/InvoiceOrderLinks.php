<?php
declare(strict_types=1);
namespace Omnigo;

/** References never change the provider ledger or create an additional debit. */
final class InvoiceOrderLinks
{
    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    private static function ref(int $company,string $connection,int|string $id,array $item):string
    {
        return hash('sha256',json_encode([$company,$connection,(string)$id,$item['doc'],$item['date'],$item['type'],$item['amount']],JSON_THROW_ON_ERROR));
    }

    private function load(int $company,bool $lock):array
    {
        $key='invoice-links:'.$company;
        $row=$this->db->one('SELECT preference_value,version FROM application_preferences WHERE preference_key=?'.($lock?$this->db->lock():''),[$key]);
        $version=(int)($row['version']??0);
        $links=$row?$this->cipher->open($company,$key,$row['preference_value']):[];
        return compact('key','version','links');
    }

    public function resolve(int $company,array $snapshot,bool $admin):array
    {
        if(empty($snapshot['deductions']['items']))return $snapshot;
        $state=$this->load($company,false);
        foreach($snapshot['deductions']['items'] as $id=>&$item){
            if(!in_array($item['order'],['','0'],true)||!TrendyolDeductionInvoices::penalty($item['type']))continue;
            $ref=self::ref($company,$snapshot['connection'],$id,$item);
            $item['order']=$state['links'][$ref]['order']??'';
            $item['manual']=$item['order']!=='';
            if($admin)$item['target']=['ref'=>$ref,'version'=>$state['version']];
        }
        unset($item);
        return $snapshot;
    }

    public function save(array $user,int $company,array $data):array
    {
        Security::admin($user);
        MarketplaceVisibility::requireVisible('Trendyol');
        $order=$data['order']??null;
        if(!is_string($order)||($order!==''&&!preg_match('/^[1-9][0-9]{2,39}$/D',$order)))Http::fail(422,'Sipariş numarasını kontrol edin.');
        return $this->db->transaction(function()use($user,$company,$data,$order){
            ['key'=>$key,'version'=>$version,'links'=>$links]=$this->load($company,true);
            $snapshot=TrendyolPaymentOrderSync::latest($this->db,$company);
            $ref=$data['ref']??null;
            $invoice=null;
            foreach($snapshot['deductions']['items']??[] as $id=>$item){
                if(in_array($item['order'],['','0'],true)&&TrendyolDeductionInvoices::penalty($item['type'])
                    &&self::ref($company,$snapshot['connection'],$id,$item)===$ref){$invoice=$item;break;}
            }
            if(!$invoice||($data['version']??null)!==$version)Http::fail(409,'Faturalar değişti. Raporu yenileyin.');
            if($order===''){
                if(!isset($links[$ref]))Http::fail(409,'Eşleşme bulunamadı.');
                unset($links[$ref]);
            }else{
                $rows=$this->db->all("SELECT order_number,ordered_at FROM profitability_orders WHERE company_id=? AND provider='trendyol' AND order_number=? LIMIT 2",[$company,$order]);
                if(count($rows)!==1||$rows[0]['order_number']!==$order||ProfitabilityCommission::day((int)$rows[0]['ordered_at'])>$invoice['date'])
                    Http::fail(422,'Bu mağazada fatura tarihinde veya öncesinde tek bir Trendyol siparişi doğrulanamadı.');
                $links[$ref]=['order'=>$order,'by'=>$user['id'],'at'=>time()];
            }
            $sealed=$this->cipher->seal($company,$key,$links);
            if($version)$this->db->run('UPDATE application_preferences SET preference_value=?,version=version+1,updated=? WHERE preference_key=?',[$sealed,time(),$key]);
            else $this->db->run('INSERT INTO application_preferences(preference_key,preference_value,version,updated) VALUES(?,?,1,?)',[$key,$sealed,time()]);
            return ['version'=>$version+1];
        });
    }
}

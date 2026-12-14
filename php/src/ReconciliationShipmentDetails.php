<?php
declare(strict_types=1);
namespace Omnigo;

/** Detailed Hepsiburada shipment warnings for the authorized connection report. */
final class ReconciliationShipmentDetails
{
    private const MAX_ORDERS=10;
    private const REASONS=[
        'Teslimat telefonu eksik'=>'missingPhone',
        'Teslimat adresi eksik'=>'missingAddress',
        'Siparişi veren kişinin adı eksik'=>'missingBuyer',
        'Teslimat ili kontrol edilmeli'=>'invalidProvince',
        'Ürün bilgisi eksik'=>'missingProduct',
    ];

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public function read(int $company,array $state):array
    {
        $orders=[];
        foreach($state['reconciliationCheck']['items']??[] as $issue){
            $reference=(string)($issue['reference']??'');
            if(($issue['area']??null)==='shipments'&&($issue['type']??null)==='missing'&&preg_match('/^[0-9]{1,40}$/D',$reference)){
                $orders[$reference]=1+($orders[$reference]??0);
            }
        }
        if(!$orders)return [];
        $orders=array_slice($orders,0,self::MAX_ORDERS,true);
        $reference=$state['reconciliationReference']['shipments']??[];
        $rows=[];
        $reasonsByIssue=self::REASONS;
        if((new UpcomingPayoutStore($this->db))->fiesta()===$company)unset($reasonsByIssue['Teslimat telefonu eksik']);
        foreach($orders as $order=>$count){
            $order=(string)$order;
            $reasons=[];
            $verifiedCount=0;
            $deliveryRows=$this->db->all("SELECT external_id,payload FROM delivery_orders
                WHERE company_id=? AND provider='Hepsiburada' AND external_id LIKE ?",[$company,$order.':%']);
            foreach($deliveryRows as $delivery){
                [, $line]=explode(':',$delivery['external_id'],2);
                $lineKey=hash('sha256',json_encode([$order,$line],JSON_THROW_ON_ERROR));
                $shipmentKey=ReconciliationReference::key('Hepsiburada:'.$lineKey);
                if(($reference[$shipmentKey]['reference']??null)!==$order
                    ||$this->db->one('SELECT 1 FROM shipment_entries WHERE company_id=? AND source_key=? LIMIT 1',[$company,$shipmentKey]))continue;
                try{
                    $payload=$this->cipher->open($company,'order:Hepsiburada:'.$delivery['external_id'],$delivery['payload']);
                }catch(\RuntimeException|\JsonException){
                    continue;
                }
                if((string)($payload['orderNumber']??'')!==$order||!isset($payload['sourceShipmentStates'][$lineKey])
                    ||in_array($payload['sourceShipmentStates'][$lineKey],['delivered','completed'],true))continue;
                $blocked=array_intersect_key($reasonsByIssue,array_flip($payload['issues']??[]));
                if(!$blocked)continue;
                $verifiedCount++;
                foreach($blocked as $reason)$reasons[$reason]=true;
            }
            $rows[]=['order'=>$order,'count'=>$count,'reasons'=>$verifiedCount===$count?array_keys($reasons):[]];
        }
        return $rows;
    }
}

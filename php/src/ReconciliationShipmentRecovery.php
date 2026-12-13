<?php
declare(strict_types=1);
namespace Omnigo;

/** Repairs only missing shipment rows with the same verified source identity and amounts. */
final class ReconciliationShipmentRecovery
{
    private const MAX_SOURCE_ORDERS=5;

    public function __construct(private Database $db,private DeliveryCipher $cipher){}

    public function run(int $company,string $provider,array $reference,array $issues): int
    {
        $name=ReconciliationReference::PROVIDERS[$provider];
        $pending=[];
        foreach($issues as $issue){
            if($issue['type']!=='missing'||$issue['area']!=='shipments')continue;
            $key=$issue['sourceKey']??'';
            $expected=$reference['shipments'][$key]??[];
            $external=$expected['deliveryReference']??'';
            if($external===''||empty($reference['deliveries'][ReconciliationReference::key($external)]['active']))continue;
            $pending[$external][$key]=$expected;
        }
        if(!$pending)return 0;
        $pending=array_slice($pending,0,self::MAX_SOURCE_ORDERS,true);
        $slots=implode(',',array_fill(0,count($pending),'?'));
        $orders=$this->db->all("SELECT * FROM delivery_orders WHERE company_id=? AND provider=? AND active=1 AND external_id IN ($slots)",
            [$company,$name,...array_keys($pending)]);
        $deliveries=new DeliveryRepository($this->db,$this->cipher);
        $shipments=new DeliveryCorrectionShipments($this->db,$this->cipher);
        $added=0;
        foreach($orders as $row){
            if(strtotime($row['updated'])>strtotime($reference['capturedAt']))continue;
            try{
                $order=$deliveries->decode($row);
                if(!empty($order['issues']))continue;
                $items=$shipments->items($company,$order);
            }catch(\JsonException|\RuntimeException $error){
                continue;
            }
            $safe=[];
            foreach($items as $item){
                $key=ReconciliationReference::key($name.':'.$item['key']);
                $expected=$pending[$row['external_id']][$key]??null;
                if(!$expected||!self::matches($order,$item['payload'],$expected))continue;
                $safe[]=['key'=>$item['key'],'payload'=>[...$item['payload'],'sourceDeliveryId'=>$row['external_id'],'orderNumber'=>$order['orderNumber']]];
            }
            if($safe)$added+=(new ShipmentOrderIngestor($this->db,$this->cipher))->ingest($company,$name,$safe);
        }
        return $added;
    }

    private static function matches(array $order,array $payload,array $expected):bool
    {
        return (string)$order['orderNumber']===$expected['reference']
            &&$payload['province']===$expected['city']
            &&strtotime($payload['orderedAt'])===strtotime($expected['orderedAt'])
            &&$payload['quantity']===$expected['quantity']
            &&($payload['invoiceCents']??null)===$expected['invoiceCents']
            &&($payload['invoiceBasis']??null)===($expected['invoiceBasis']??null)
            &&!in_array($payload['marketplaceShipping'],['cancelled','undelivered','unknown','review'],true)
            &&empty($payload['marketplaceCancellation']['cancelledQuantity']);
    }
}

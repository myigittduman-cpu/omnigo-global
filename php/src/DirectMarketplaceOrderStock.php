<?php
declare(strict_types=1);
namespace Omnigo;

/** Each known order line owns a durable reservation in its non-PII order snapshot. */
final class DirectMarketplaceOrderStock
{
    public function __construct(private Database $db) {}

    public function apply(int $company,string $provider,array $order,array $previous): array
    {
        $label=MarketplaceStockJob::DIRECT_WRITES[$provider]??null;
        $pool=new InventoryCommonStock($this->db);
        if(!$label||!$pool->enabled($company))return $order;
        if($provider==='amazontr'&&($order['stockFulfillment']??null)!=='MERCHANT')
            return $order+array_intersect_key($previous,['stockReservations'=>true,'stockReturns'=>true]);
        $reservations=$previous['stockReservations']??[];
        $returns=$previous['stockReturns']??[];
        $returned=[];
        foreach($returns as $claim)$returned[$claim['line']]=($returned[$claim['line']]??0)+$claim['quantity'];
        $orderState=$order['state']??'';
        foreach($order['products']??[] as $line){
            $id=$line['lineId'];
            $sku=InventoryLiveSkuIdentity::normalize($line['sku']);
            $status=$order['directLineStates'][$id]??$orderState;
            // An order-level return is not an item-level cancellation or a verified restock.
            if($orderState==='RETURNED'||$status==='RETURNED')continue;
            $cancelled=in_array($orderState,['CANCELLED','CANCELED','REFUSED'],true)
                ||in_array($status,['CANCELLED','CANCELED','REFUSED'],true);
            if($sku===''||(!$cancelled&&!in_array($status,['STAGING','WAITING_ACCEPTANCE','WAITING_DEBIT','WAITING_DEBIT_PAYMENT',
                'SHIPPING','SHIPPED','TO_COLLECT','RECEIVED','CLOSED'],true)))continue;
            $prior=$reservations[$id]??null;
            if($prior&&$prior['sku']!==$sku)continue;
            $matched=$this->db->all("SELECT DISTINCT product_key FROM inventory_listings
                WHERE company_id=? AND provider=? AND UPPER(TRIM(sku))=? AND remote_id NOT LIKE 'order-sku:%' LIMIT 2",[$company,$label,$sku]);
            if(count($matched)!==1||($prior&&$prior['product']!==$matched[0]['product_key']))continue;
            $product=$matched[0]['product_key'];
            (new InventoryStock($this->db))->product($company,$product);
            $net=$cancelled?0:max(0,$line['quantity']-($returned[$id]??0));
            $pool->order($company,['provider'=>$label,'orderNumber'=>$order['externalId'],'placedAt'=>$order['createdAt'],
                'cancelledDelta'=>$cancelled?(int)($prior['quantity']??0):0,'restockRequired'=>0,
                'lineKey'=>hash('sha256',$order['externalId']."\0".$id),'productKey'=>$product],
                $prior===null?null:['consumed'=>$prior['quantity']],$net);
            $reservations[$id]=['sku'=>$sku,'product'=>$product,'quantity'=>$net];
        }
        if($reservations)$order['stockReservations']=$reservations;
        if($returns)$order['stockReturns']=$returns;
        return $order;
    }

    /** Item-level receipt starts a pending return. Saleability is verified against the source catalogue. */
    public function received(int $company,string $provider,array $claims): void
    {
        $label=MarketplaceStockJob::DIRECT_WRITES[$provider]??null;
        $pool=new InventoryCommonStock($this->db);
        if(!$label||!$pool->enabled($company))return;
        $confirmed=match($provider){
            'amazontr'=>['return:received'],
            'mediamarkt','teknosa'=>['RECEIVED'],
            default=>[],
        };
        if(!$confirmed)return;
        $groups=[];
        foreach($claims as $claim){
            if(($claim['kind']??null)!=='return'||!in_array($claim['status']??null,$confirmed,true)
                ||!is_int($claim['quantity']??null)||$claim['quantity']<1||!is_string($claim['createdAt']??null)
                ||empty($claim['lineId'])||empty($claim['id']))continue;
            $groups[$claim['orderNumber']][]=$claim;
        }
        foreach($groups as $external=>$items){
            $row=$this->db->one('SELECT id,payload FROM recent_orders WHERE company_id=? AND provider=? AND external_id=?'.$this->db->lock(),
                [$company,$provider,(string)$external]);
            if(!$row)continue;
            $order=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
            if($provider==='amazontr'&&($order['stockFulfillment']??null)!=='MERCHANT')continue;
            $original=$order;
            foreach($items as $claim){
                $id=$claim['lineId'];$key=hash('sha256',$claim['id']);$line=$order['stockReservations'][$id]??null;
                $prior=$order['stockReturns'][$key]??null;
                if(!$line||($prior!==null&&($prior['line']!==$id||!is_int($prior['quantity'])||$prior['quantity']<1)))continue;
                // A receipt can grow as units arrive. Ignore replays and older snapshots.
                $increase=$claim['quantity']-($prior['quantity']??0);
                if($increase<=0||$increase>$line['quantity'])continue;
                (new InventoryStock($this->db))->product($company,$line['product']);
                $net=$line['quantity']-$increase;
                $pool->order($company,['provider'=>$label,'orderNumber'=>(string)$external,'placedAt'=>$order['createdAt'],
                    'cancelledDelta'=>0,'restockRequired'=>$increase,'confirmedReturnDelta'=>$increase,
                    'lineKey'=>hash('sha256',$external."\0".$id),'productKey'=>$line['product']],
                    ['consumed'=>$line['quantity']],$net);
                $order['stockReservations'][$id]['quantity']=$net;
                $order['stockReturns'][$key]=['line'=>$id,'quantity'=>$claim['quantity']];
            }
            if($order!==$original)$this->db->run('UPDATE recent_orders SET payload=? WHERE company_id=? AND id=?',
                [json_encode($order,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$company,$row['id']]);
        }
    }
}

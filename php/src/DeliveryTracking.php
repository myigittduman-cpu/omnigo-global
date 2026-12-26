<?php
declare(strict_types=1);
namespace Omnigo;

/** Genel yanıt alıcı, sipariş, adres veya belge bilgisi içermez. */
final class DeliveryTracking
{
    public function __construct(private Database $db,private DeliveryCipher $cipher) {}

    public function lookup(mixed $code,?int $storeId=null): array
    {
        if(!is_string($code)||!preg_match('/^[0-9]{8}$/D',$code))Http::fail(404,'Teslimat kodu bulunamadı. Kodu kontrol edin.');
        $read=function()use($code,$storeId){
            $record=$this->db->one('SELECT * FROM '.DeliveryTrackingSchema::TABLE.' WHERE code=?',[$code]);
            if(!$record||($storeId!==null&&(int)$record['company_id']!==$storeId))Http::fail(404,'Teslimat kodu bulunamadı. Kodu kontrol edin.');
            $company=(int)$record['company_id'];
            $ids=json_decode($record['order_ids'],true,16,JSON_THROW_ON_ERROR);
            if(!$ids||count($ids)>250)Http::fail(404,'Teslimat bilgisi bulunamadı.');
            $rows=$this->db->all('SELECT * FROM delivery_orders WHERE company_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',[$company,...$ids]);
            if(count($rows)!==count($ids))Http::fail(404,'Teslimat bilgisi bulunamadı.');
            $repository=new DeliveryRepository($this->db,$this->cipher);
            $orders=$repository->operationalBatch($rows);
            foreach($orders as $order){
                if(!hash_equals($record['document_key'],DeliveryDispatchScope::documentKey($order))||!empty($order['details']['superseded'])){
                    Http::fail(404,'Teslimat bilgisi bulunamadı.');
                }
            }
            return ['code'=>$code,...DeliveryTrackingStatus::describe($orders),'checkedAt'=>gmdate('c')];
        };
        return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
    }
}

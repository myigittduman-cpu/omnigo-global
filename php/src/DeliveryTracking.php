<?php
declare(strict_types=1);
namespace Omnigo;

/** Return only allowlisted, masked fields on supported store tracking pages. */
final class DeliveryTracking
{
    public function __construct(private Database $db,private DeliveryCipher $cipher) {}

    private static function summary(array $orders): array
    {
        $order=$orders[0];
        $details=$order['details']??[];
        $name=trim($details['recipientName']??'')?:trim($order['recipientName']??'');
        $address=trim($details['deliveryAddress']??'')?:trim($order['address']??'');
        $phone=trim($details['phone']??'')?:trim($order['phone']??'');
        $initials=[];
        foreach(preg_split('/\s+/u',$name,-1,PREG_SPLIT_NO_EMPTY) as $word){
            $initials[]=preg_match('/^([\p{L}])./u',$word,$m)?$m[1].'***':'***';
        }
        $recipient=['name'=>implode(' ',$initials)];
        if($address!=='')$recipient['address']=(preg_match('/^(\p{L}{1,3})\p{L}/u',$address,$m)?$m[1]:'').'********';
        if($phone!=='')$recipient['phone']=preg_match('/[0-9]([0-9]{2})$/D',preg_replace('/[\s().-]/','',$phone),$m)?'*********'.$m[1]:'***********';
        $identity=trim((string)($details['identityNumber']??$details['tcKimlikNo']??$details['taxNumber']??''));
        if(($details['customerType']??'')!=='Kurumsal'&&preg_match('/^[1-9][0-9]{10}$/D',$identity)){
            $recipient['identity']='*********'.substr($identity,-2);
        }
        $products=[];
        foreach($orders as $part){
            foreach($part['details']['products']??$part['products']??[] as $item){
                $quantity=(int)($item['quantity']??0);
                if($quantity<1)continue;
                $title=trim($item['title']??'')?:'Ürün';
                $products[]=['title'=>$title,'quantity'=>$quantity];
            }
        }
        return ['recipient'=>$recipient,'products'=>$products];
    }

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
            $result=['code'=>$code,...DeliveryTrackingStatus::describe($orders),'checkedAt'=>gmdate('c')];
            if(in_array($storeId,[1,2,4],true))$result['summary']=self::summary($orders);
            return $result;
        };
        return $this->db->pdo->inTransaction()?$read():$this->db->transaction($read);
    }
}

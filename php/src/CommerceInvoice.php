<?php
declare(strict_types=1);
namespace Omnigo;

/** Mevcut sipariş kaydını yalnız okur; vergi/firma/ürün eşleştirmesini uydurmaz. */
final class CommerceInvoice
{
    public static function source(Database $db,int $company,int $id):array
    {
        $r=$id<0?$db->one('SELECT provider,external_id,payload FROM recent_orders WHERE company_id=? AND id=?',[$company,-$id]):$db->one('SELECT kind,payload FROM records WHERE company_id=? AND id=?',[$company,$id]);
        if(!$r)Http::fail(404,'Faturaya kaynak sipariş bulunamadı.');$provider=$id<0?$r['provider']:substr($r['kind'],6);
        if(!isset(OrderList::PROVIDERS[$provider])||($id>0&&!str_starts_with($r['kind'],'order_')))Http::fail(404,'Faturaya kaynak sipariş bulunamadı.');
        $order=json_decode($r['payload'],true,64,JSON_THROW_ON_ERROR);
        if(($order['cancelCents']??0)>0||($order['returnCents']??0)>0||in_array(strtoupper($order['state']??''),['CANCELED','CANCELLED','RETURNED','REFUNDED','REFUSED'],true))Http::fail(409,'İptal/iade içeren siparişin fatura kalemleri ayrıca kontrol edilmeli.');
        if(!is_string($order['externalId']??null)||!is_int($order['grossCents']??null)||$order['grossCents']<1||empty($order['products']))Http::fail(409,'Siparişin fatura bilgileri eksik.');
        return ['provider'=>$provider,'order'=>$order,'hash'=>hash('sha256',$r['payload'])];
    }
    public static function marketplace(Database $db,int $company,array $input):array
    {
        $id=$input['orderId']??null;if(!is_int($id)||$id===0)Http::fail(400,'Bir kaynak sipariş seçin.');$source=self::source($db,$company,$id);
        $result=self::document($source['order'],$input);
        return ['source'=>'marketplace','orderId'=>$id,'sourceHash'=>$source['hash'],'sourceProvider'=>$source['provider'],'sourceId'=>$source['order']['externalId'],'document'=>$result];
    }
    public static function website(Database $db,DeliveryCipher $cipher,int $company,array $input):array
    {
        $key=Validation::text($input['paymentJob']??null,'Site ödeme kaydı',32);$source=self::websiteSource($db,$cipher,$company,$key);$order=$source['order'];
        return ['source'=>'website','paymentJob'=>$key,'sourceId'=>$order['externalId'],'sourceProvider'=>'website','sourceHash'=>$source['hash'],'document'=>self::document($order,$input)];
    }
    public static function websiteSource(Database $db,DeliveryCipher $cipher,int $company,string $key):array
    {
        $queue=new CommerceQueue($db,$cipher);$row=$queue->internal($company,$key);$result=$queue->result($row);
        if($row['operation']!=='checkout'||$row['state']!=='completed'||($result['paymentStatus']??'')!=='test_paid'||($result['testMode']??false)!==true)Http::fail(409,'Önce doğrulanmış bir site test ödemesi seçin.');
        $p=$queue->payload($row);$order=['externalId'=>'WEB-'.$key,'grossCents'=>$p['amountCents'],'createdAt'=>gmdate('c',(int)$row['created']),'products'=>array_map(static fn($line)=>['sku'=>$line['key'],'title'=>$line['title'],'quantity'=>$line['quantity'],'grossCents'=>$line['unitCents']*$line['quantity']],$p['lines'])];
        return ['order'=>$order,'hash'=>hash('sha256',CommerceTransport::json($order))];
    }
    public static function requestKey(array $invoice):string
    {return hash('sha256','invoice:'.$invoice['sourceProvider'].':'.$invoice['sourceId']);}
    public static function document(array $order,array $input):array
    {
        $contact=Validation::text($input['contactId']??null,'Paraşüt müşteri kimliği',24);if(!ctype_digit($contact))Http::fail(400,'Paraşüt müşteri kimliği geçersiz.');
        $date=Validation::date($input['issueDate']??null);$mapping=(array)($input['products']??[]);$details=[];$sum=0;
        foreach($order['products'] as $p){$sku=$p['sku']??'';$m=(array)($mapping[$sku]??[]);$remote=$m['id']??'';$vat=$m['vatRate']??null;$qty=$p['quantity']??null;$gross=$p['grossCents']??null;
            if(!is_string($sku)||$sku===''||!is_string($remote)||!ctype_digit($remote)||!is_int($vat)||$vat<0||$vat>100||!is_int($qty)||$qty<1||$qty>10000||!is_int($gross)||$gross<1||$gross>999999999||($p['cancelCents']??0)>0||($p['returnCents']??0)>0)Http::fail(409,'Ürün eşleştirmesi, KDV, adet veya kaynak kalem tutarı eksik.');
            $den=(100+$vat)*$qty;$scaled=intdiv($gross*10000+intdiv($den,2),$den);
            if(intdiv($scaled*$qty*(100+$vat)+5000,10000)!==$gross)Http::fail(409,'Kalem yuvarlaması sipariş tutarıyla eşleşmiyor; fatura kontrol edilmeli.');
            $sum+=$gross;$unit=intdiv($scaled,10000).'.'.str_pad((string)($scaled%10000),4,'0',STR_PAD_LEFT);
            $details[]=['type'=>'sales_invoice_details','attributes'=>['quantity'=>$qty,'unit_price'=>$unit,'vat_rate'=>$vat,'description'=>WebsiteModel::text($p['title']??$sku,180)],'relationships'=>['product'=>['data'=>['type'=>'products','id'=>$remote]]]];
        }
        if($sum!==$order['grossCents'])Http::fail(409,'Kalem toplamı sipariş tutarıyla eşleşmiyor.');
        $orderDate=substr((string)($order['createdAt']??''),0,10);Validation::date($orderDate);
        return ['data'=>['type'=>'sales_invoices','attributes'=>['item_type'=>'invoice','issue_date'=>$date,'currency'=>'TRL','order_no'=>$order['externalId'],'order_date'=>$orderDate,'description'=>'Omnigo test aktarımı · '.$order['externalId']],
            'relationships'=>['contact'=>['data'=>['type'=>'contacts','id'=>$contact]],'details'=>['data'=>$details]]]];
    }
    public static function uuid(string $job):string
    {
        $hex=hash('sha256','omnigo-parasut-invoice:'.$job);return substr($hex,0,8).'-'.substr($hex,8,4).'-5'.substr($hex,13,3).'-a'.substr($hex,17,3).'-'.substr($hex,20,12);
    }
}

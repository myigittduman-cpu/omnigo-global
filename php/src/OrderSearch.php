<?php
declare(strict_types=1);
namespace Omnigo;

/** Search the complete date/provider scope; plaintext customer data is never persisted. */
final class OrderSearch
{
    public function __construct(private Database $db,private ?OrderDetails $details){}
    public function page(int $company,string $source,string $where,array $args,string $ordering,int $page,string $query,bool $management=false,string $province='all',int $size=OrderList::PAGE_SIZE,string $status='all',array $web=[]):array
    {
        $stack=array_reverse($web);
        $search=new ShipmentSearch($query);$total=0;$selected=[];$tail=[];$offset=0;
        do{
            $rows=$this->db->all('SELECT id,kind,payload,updated FROM '.$source.' WHERE '.$where.' ORDER BY '.$ordering.' LIMIT 100 OFFSET '.$offset,$args);
            $items=array_map(self::item(...),$rows);
            if($this->details)$items=$this->details->summaries($company,$items,false,$management,includeStatus:$status!=='all');
            if($stack)$items=self::mergeWeb($items,$stack,count($rows)<100);
            foreach($items as $item){
                if($status!=='all'&&!self::matchesStatus($item,$status))continue;
                $destinations=$item['destinations']??[];
                if($province!=='all'&&!in_array($province,array_column($destinations,'province'),true))continue;
                $numbers=[(string)($item['externalId']??''),...($item['orderNumbers']??[])];
                if(!in_array($query,$numbers,true)&&!$search->matches([
                    'customerName'=>implode(' ',$item['customerNames']??[]),
                    'recipientName'=>implode(' ',$item['recipientNames']??[]),
                    'phone'=>implode(' ',$item['phones']??[]),
                    'deliveryAddress'=>implode(' ',$item['deliveryAddresses']??[]),
                    'recipientEmail'=>implode(' ',array_column($destinations,'email')),
                    'province'=>implode(' ',array_column($destinations,'province')?:($item['provider']==='Vizyona Web'?($item['cities']??[]):[])),
                    'invoiceName'=>implode(' ',array_column($destinations,'company')),
                    'invoiceAddress'=>implode(' ',[...array_column($destinations,'billingAddress'),...array_column($destinations,'billingCity'),...array_column($destinations,'billingDistrict')]),
                    'district'=>implode(' ',array_column($destinations,'district')),
                    'productName'=>implode(' ',$numbers).' '.implode(' ',array_map(fn($p)=>($p['title']??'').' '.($p['sku']??''),$item['products']??[])),
                ]))continue;
                if($total%$size===0)$tail=[];$tail[]=$item;
                if($total>=$size*$page&&$total<$size*($page+1))$selected[]=$item;
                $total++;
            }
            $offset+=count($rows);
        }while(count($rows)===100);
        $last=max(0,(int)ceil($total/$size)-1);
        return ['items'=>$page>$last?$tail:$selected,'total'=>$total,'page'=>min($page,$last)];
    }
    /** Merge newest first before filtering and pagination. Retain older rows for the next SQL batch. */
    public static function mergeWeb(array $items,array &$stack,bool $final):array
    {
        $merged=[];
        foreach($items as $item){
            $time=strtotime($item['createdAt']??'');
            while($stack&&strtotime(end($stack)['createdAt'])>=$time)$merged[]=array_pop($stack);
            $merged[]=$item;
        }
        if($final)while($stack)$merged[]=array_pop($stack);
        return $merged;
    }

    public static function matchesStatus(array $item,string $status):bool
    {
        $state=strtoupper(strtr((string)($item['state']??''),['ı'=>'I','İ'=>'I','ş'=>'S','Ş'=>'S']));
        $gross=$item['grossCents']??0;
        $cancel=$item['cancelCents']??0;
        $refund=$item['returnCents']??0;
        $fullReturn=in_array($state,['RETURNED','REFUNDED','IADE EDILDI'],true)||($gross>0&&$refund>=$gross);
        $fullCancel=in_array($state,['CANCELLED','CANCELED','REFUSED','IPTAL EDILDI'],true)||($gross>0&&$cancel>=$gross);
        if($status==='returned'&&($fullReturn||$refund>0))return true;
        if($status==='cancelled'&&($fullCancel||$cancel>0||($item['cancellation']['cancelledQuantity']??0)>0))return true;
        if($fullReturn||$fullCancel)return false;
        $display=$item['displayRowStatus']??'';
        if($display==='completed')return $status==='delivered';
        if($display==='shipped')return $status==='shipped';
        if($display==='cancelled'&&!$refund)return $status==='cancelled';
        foreach($item['products']??[] as $product){
            if(($product['shippingState']??'')===$status&&($state==='MIXED'||$state==='BIRDEN FAZLA ISLEM DURUMU'))return true;
        }
        $labels=explode(' / ',(string)($item['statusLabel']??''));
        $known=false;
        foreach($labels as $label){
            $mapped=match($label){
                'Hazırlanıyor'=>'pending','Kargolandı'=>'shipped','Teslim edildi'=>'delivered',
                'İptal edildi'=>'cancelled','İade edildi'=>'returned',default=>null,
            };
            if($mapped===$status)return true;
            if($mapped!==null)$known=true;
        }
        if($known)return false;
        if($item['provider']==='Vizyona Web'&&$state==='APPROVED')return $status==='pending';
        $mapped=OrderShipping::state($item['provider'],$item['state']??'');
        if($mapped!=='unknown')return $mapped===$status;
        return match($state){
            'STAGING','SHIPPING','WAITING_ACCEPTANCE','WAITING_DEBIT','WAITING_DEBIT_PAYMENT','UNSHIPPED','PENDING','NEW','CREATED','HAZIRLANIYOR','KARGOYA VERILECEK','YENI SIPARIS','SEVK BEKLIYOR','SEVKIYAT BEKLIYOR'=>'pending',
            'SHIPPED','TO_COLLECT','DISPATCHED','KARGODA','KARGOLANDI','SEVK EDILDI','KARGOYA VERILDI'=>'shipped',
            'RECEIVED','CLOSED','DELIVERED','COMPLETED','TESLIM EDILDI','TAMAMLANDI'=>'delivered',
            default=>null,
        }===$status;
    }

    public static function item(array $row):array
    {
        $value=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR);
        return ['id'=>$row['kind']==='order_website'?$row['id']:(int)$row['id'],'provider'=>OrderList::READ_PROVIDERS[substr($row['kind'],6)],...array_intersect_key($value,array_flip(['externalId','createdAt','state','grossCents','amazonRemainingCents','cancelCents','returnCents','refundsVerified','products','orderNumbers'])),'updatedAt'=>$row['updated']];
    }
}

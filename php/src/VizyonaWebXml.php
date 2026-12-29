<?php
declare(strict_types=1);
namespace Omnigo;

/** Parse a complete Entegra website export with optional encrypted delivery details. */
final class VizyonaWebXml
{
    public static function parse(string $xml,?DeliveryCipher $cipher=null):array
    {
        if(trim($xml)===''||strlen($xml)>8388608||str_contains($xml,"\0")||
           preg_match('/<!DOCTYPE|<!ENTITY/i',$xml))throw self::invalid();
        $document=new \DOMDocument();
        $previous=libxml_use_internal_errors(true);
        try{
            libxml_clear_errors();
            if(!$document->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)||libxml_get_errors()||
               $document->doctype!==null)throw self::invalid();
        }finally{
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root=$document->documentElement;
        if(!$root||$root->tagName!=='orders'||$root->namespaceURI!==null)throw self::invalid();
        $rows=[];
        foreach(self::children($root,'order') as $order){
            $id=self::text($order,'or_no');
            if(!preg_match('/^[0-9]{1,128}$/D',$id)||isset($rows['id:'.$id]))throw self::invalid();
            $items=[];
            foreach(self::children(self::element($order,'order_products'),'order_product') as $product){
                $quantity=self::text($product,'qty');
                if(self::text($product,'or_no')!==$id||self::text($product,'currency')!=='TL'||
                   !preg_match('/^[1-9][0-9]{0,8}$/D',$quantity))throw self::invalid();
                $items[]=['sku'=>self::text($product,'product_code'),'name'=>self::text($product,'name'),'quantity'=>(int)$quantity];
            }
            $rows['id:'.$id]=['externalId'=>$id,'orderNo'=>$id,'date'=>self::date(self::text($order,'or_datetime')),
                'totalCents'=>self::cents(self::text($order,'or_total')),'status'=>self::status($order),'items'=>$items];
            if($cipher){
                $contact=self::contact($order);
                if($contact)$rows['id:'.$id]['contactCipher']=$cipher->seal(1,'vizyona-web-contact',$contact);
            }
        }
        return array_values($rows);
    }

    private static function contact(\DOMElement $order):array
    {
        $fields=['or_name'=>'name','or_surname'=>'surname','or_email'=>'email','or_phone'=>'phone',
            'or_address'=>'address','or_citys'=>'city','or_city_detail'=>'district','or_company'=>'company',
            'customer_business_name'=>'businessName','or_fatura_address'=>'billingAddress',
            'or_fatura_citys'=>'billingCity','or_fatura_city_detail'=>'billingDistrict'];
        $values=[];
        foreach($order->childNodes as $node){
            if(!$node instanceof \DOMElement||!isset($fields[$node->tagName])||$node->namespaceURI!==null||$node->childElementCount)continue;
            $text=trim(preg_replace('/\s+/u',' ',$node->textContent));
            if($text!=='')$values[$fields[$node->tagName]]=$text;
        }
        $values['name']=trim(($values['name']??'').' '.($values['surname']??''));
        $values['company']=$values['company']??$values['businessName']??'';
        unset($values['surname'],$values['businessName']);
        return array_filter($values,static fn($value)=>$value!=='');
    }

    private static function invalid():\UnexpectedValueException
    {
        return new \UnexpectedValueException('Vizyona web siparişlerinin XML içeriği doğrulanamadı.');
    }

    /** Require a non-empty collection and reject errors mixed into a partial response. */
    private static function children(\DOMElement $parent,string $name):\Generator
    {
        $seen=false;
        foreach($parent->childNodes as $node){
            if($node instanceof \DOMComment||($node instanceof \DOMText&&trim($node->textContent)===''))continue;
            if(!$node instanceof \DOMElement||$node->tagName!==$name||$node->namespaceURI!==null)throw self::invalid();
            $seen=true;
            yield $node;
        }
        if(!$seen)throw self::invalid();
    }

    private static function element(\DOMElement $parent,string $name):\DOMElement
    {
        $result=null;
        foreach($parent->childNodes as $node){
            if(!$node instanceof \DOMElement||$node->tagName!==$name)continue;
            if($result!==null||$node->namespaceURI!==null)throw self::invalid();
            $result=$node;
        }
        return $result??throw self::invalid();
    }

    private static function text(\DOMElement $parent,string $name):string
    {
        $node=self::element($parent,$name);
        if($node->childElementCount||trim($node->textContent)==='')throw self::invalid();
        return trim($node->textContent);
    }

    private static function date(string $raw):string
    {
        $format='d.m.Y - H:i';
        $date=\DateTimeImmutable::createFromFormat('!'.$format,$raw,new \DateTimeZone('Europe/Istanbul'));
        if(!$date||$date->format($format)!==$raw)throw self::invalid();
        return $date->format(DATE_ATOM);
    }

    private static function cents(string $raw):int
    {
        if(!preg_match('/^([0-9]{1,13})(?:\.([0-9]{1,4}))?$/D',$raw,$parts))throw self::invalid();
        $fraction=str_pad($parts[2]??'',4,'0');
        return (int)$parts[1]*100+(int)substr($fraction,0,2)+(int)($fraction[2]>='5');
    }

    private static function status(\DOMElement $order):string
    {
        $status=self::text($order,'or_status');
        $last=trim(self::element($order,'or_last_status')->textContent);
        if(preg_match('/[İiIı](?:ptal|ade)|redded|cancel|refund|return/iu',$last))return 'unknown';
        return match($status){
            'Onaylandı'=>'approved',
            'Onay Bekliyor','Onay bekliyor','Beklemede'=>'pending',
            default=>'unknown',
        };
    }
}

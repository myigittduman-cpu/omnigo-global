<?php
declare(strict_types=1);
namespace Omnigo;

/** Plan a reversible cutover without modifying the catalog or queuing marketplace writes. */
final class FiestaParasutCatalogPlan
{
    public static function id(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^[1-9][0-9]{0,23}$/D',$value))throw new CommerceFailure('Paraşüt kayıt numarası doğrulanamadı.');
        return $value;
    }

    public static function mainWarehouse(array $warehouses):string
    {
        $named=$primary=[];
        foreach($warehouses as $warehouse){
            if(($warehouse['archived']??null)!==false)continue;
            $id=self::id($warehouse['id']??null);
            if(mb_strtoupper(trim($warehouse['name']??''))==='ANA DEPO')$named[]=$id;
            if(($warehouse['primary']??null)===true)$primary[]=$id;
        }
        if(count($named)!==1||($primary&&$primary!==$named))throw new CommerceFailure('Ana depo tekil olarak doğrulanamadı.');
        return $named[0];
    }

    /** Validate the entire paginated collection before calculating any archive candidates. */
    public static function complete(array $pages):array
    {
        $first=$pages[0]??null;
        $count=$first['pages']??null;
        $total=$first['total']??null;
        if(!is_int($count)||$count<1||count($pages)!==$count||!array_is_list($pages)||!is_int($total)||$total<1)
            throw new CommerceFailure('Eksik veya boş Paraşüt listesiyle geçiş yapılamaz.');
        $ids=$result=[];
        foreach($pages as $i=>$page){
            if(($page['page']??null)!==$i+1||($page['pages']??null)!==$count||($page['total']??null)!==$total||
               empty($page['rows'])||!is_array($page['rows'])||!array_is_list($page['rows'])||count($page['rows'])>25)
                throw new CommerceFailure('Sayfa sırası veya kayıt sayısı değişti.');
            foreach($page['rows'] as $row){
                $id=self::id($row['id']??null);
                if(isset($ids[$id]))throw new CommerceFailure('Yinelenen Paraşüt kartı.');
                $ids[$id]=true;
                $result[]=$row;
            }
        }
        if(count($result)!==$total)throw new CommerceFailure('Ürün sayısı doğrulanamadı.');
        return $result;
    }

    /** Return absolute targets only after an approved, finalized document and matching warehouse read. */
    public static function targets(array $card,array $document,array $approval,array $level,array $listings):array
    {
        if(($document['company']??null)!==4||($approval['company']??null)!==4||!is_int($approval['actor']??null)||$approval['actor']<1||
            !is_string($approval['order']??null)||$approval['order']===''||($document['order']??null)!==$approval['order']||
            ($document['status']??null)!=='finalized'||($document['cancelled']??true)!==false||($document['returned']??true)!==false||
            !is_string($document['invoice']??null)||$document['invoice']===''||($approval['invoice']??null)!==$document['invoice']||
            ($document['warehouse']??null)!==$card['warehouse']||($document['sku']??null)!==$card['sku']||$card['hold']!==null||
            !is_int($document['units']??null)||$document['units']<1||($approval['units']??null)!==$document['units']||
            ($approval['sku']??null)!==$card['sku']||($level['warehouse']??null)!==$card['warehouse']||
            ($level['product']??null)!==($document['product']??null)||($document['product']??null)!==$card['id']||
            !is_int($level['quantity']??null)||$level['quantity']<0||$level['quantity']!==$card['quantity']-$document['units'])
            throw new CommerceFailure('Fatura onayı, satır adedi veya ana depo hareketi doğrulanamadı.');
        $out=[];
        foreach($listings as $row){
            if(($row['company_id']??null)!==4||($row['product_key']??null)!==$card['key']||empty($row['provider'])||empty($row['listing_key']))
                throw new CommerceFailure('İlanın ürün veya firma bağlantısı doğrulanamadı.');
            $key=hash('sha256',CommerceTransport::json([4,$document['invoice'],$card['key'],$row['provider'],$row['listing_key']]));
            $out[$key]=['provider'=>$row['provider'],'listing'=>$row['listing_key'],'quantity'=>$level['quantity']];
        }
        return $out;
    }
}

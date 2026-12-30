<?php
declare(strict_types=1);
namespace Omnigo;

/** Plan a reversible cutover without modifying the catalog or queuing marketplace writes. */
final class FiestaParasutCatalogPlan
{
    public static function mainWarehouse(array $warehouses):string
    {
        $named=$primary=[];
        foreach($warehouses as $warehouse){
            if(($warehouse['archived']??null)!==false)continue;
            $id=ParasutInventory::id($warehouse['id']??null);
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
                $id=ParasutInventory::id($row['id']??null);
                if(isset($ids[$id]))throw new CommerceFailure('Yinelenen Paraşüt kartı.');
                $ids[$id]=true;
                $result[]=$row;
            }
        }
        if(count($result)!==$total)throw new CommerceFailure('Ürün sayısı doğrulanamadı.');
        return $result;
    }

    private static function index(array $rows,string $skuField):array
    {
        $codes=$bars=[];
        foreach($rows as $i=>$row){
            $key=mb_strtoupper(trim((string)($row[$skuField]??'')));
            $bar=trim((string)($row['barcode']??''));
            if($key!=='')$codes[$key][]=$i;
            if(InventoryCatalog::validGtin($bar))$bars[$bar][]=$i;
        }
        return [$codes,$bars];
    }

    public static function plan(array $old,array $productPages,array $warehouses,array $levels):array
    {
        $main=self::mainWarehouse($warehouses);
        $items=array_filter(self::complete($productPages),static fn(array $p)=>($p['archived']??null)===false);
        if(!$items)throw new CommerceFailure('Etkin Paraşüt ürünü yok.');
        [$oldCodes,$oldBars]=self::index($old,'sku');
        [$codes,$bars]=self::index($items,'code');
        $cards=$retained=$issues=$claimed=[];
        foreach($items as $p){
            $id=ParasutInventory::id($p['id']);
            $sku=trim((string)($p['code']??''));$code=mb_strtoupper($sku);
            $barcode=trim((string)($p['barcode']??''));
            $keys=array_unique(array_merge($oldCodes[$code]??[],$oldBars[$barcode]??[]));
            $local=count($keys)===1?$old[reset($keys)]:null;
            $reason=null;
            if($sku===''||empty($p['name']))$reason='missing_identity';
            elseif(count($codes[$code])>1||count($bars[$barcode]??[])>1||count($keys)>1)$reason='ambiguous_identity';
            elseif($local&&$barcode!==''&&($local['barcode']??'')!==''&&$local['barcode']!==$barcode)$reason='barcode_conflict';
            elseif($local&&$local['sku']!==$sku&&(!InventoryCatalog::validGtin($barcode)||$local['barcode']!==$barcode))$reason='code_conflict';
            if($reason!==null){$issues[$id]=$reason;continue;}
            $key=$local['product_key']??hash('sha256','fiesta:parasut:'.$id);
            if(isset($claimed[$key]))throw new CommerceFailure('Bir Omnigo kartına birden fazla ürün eşleşti.');
            $claimed[$key]=true;
            if($local)$retained[$key]=true;
            $stocks=[];
            foreach($levels[$id]??[] as $r){
                if(($r['product']??null)!==$id)throw new CommerceFailure('Stok başka ürüne ait.');
                if(($r['warehouse']??null)===$main)$stocks[]=$r['quantity']??null;
            }
            $q=count($stocks)===1?$stocks[0]:null;
            if(($p['tracked']??null)!==true)$reason='not_tracked';
            elseif(!is_int($q)||$q<0)$reason='unverified_level';
            elseif(in_array($code,['FA113430046','FA40109235'],true)||in_array(strtoupper($local['sku']??''),['FA113430046','FA40109235'],true))$reason='held';
            $cards[$id]=['id'=>$id,'key'=>$key,'sku'=>$sku,'title'=>$p['name'],'warehouse'=>$main,'reported'=>$q,
                'quantity'=>$reason===null?$q:0,'hold'=>$reason,'vat'=>$p['vat']??null];
        }
        $archive=array_values(array_diff(array_column($old,'product_key'),array_keys($retained)));
        return ['warehouse'=>$main,'cards'=>$cards,'issues'=>$issues,'archiveCandidates'=>$archive,
            'canReview'=>!$issues&&count($cards)>0&&!array_filter($cards,static fn($r)=>$r['hold']==='unverified_level')];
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

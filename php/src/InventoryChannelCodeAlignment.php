<?php
declare(strict_types=1);
namespace Omnigo;

/** Resolve only the explicitly reviewed, seller-specific code formats of a single store. */
final class InventoryChannelCodeAlignment
{
    private static function code(string $value):string
    {
        return str_replace('İ','I',InventoryLiveSkuIdentity::normalize($value));
    }

    /** Never strip arbitrary suffixes from a product code, a variant or a write identifier. */
    private static function source(array $row,array $evidence,string $gtin,string $reference):?string
    {
        $sku=self::code($row['sku']);
        if(!$sku||!empty($evidence['stockHasVariants'])||!empty($evidence['pttIdentifierConflict']))return null;
        if($row['provider']==='PTT AVM'&&preg_match('/^(.+)-[0-9]{1,6}$/D',$sku,$m)){
            if(self::code($evidence['stockBarcode']??'')!==$sku)return null;
            $productCodes=array_filter([$evidence['pttGtin']??'',$evidence['pttEan']??'']);
            if(!$productCodes)return null;
            foreach($productCodes as $barcode){
                if($gtin===''?$barcode!==$reference:InventoryProductMatch::barcode($barcode)!==$gtin)return null;
            }
            return $m[1];
        }
        if($gtin!==''&&$row['provider']==='n11'&&preg_match('/^([^\t]+)\t([0-9]+)$/D',$sku,$m)
            &&InventoryProductMatch::barcode($m[2])===$gtin)return $m[1];
        return null;
    }

    public static function plans(array $cards,array $byCard,array $cuts,array $protected,array $categories,array $permitted,array $sellerProof=[]):array
    {
        $index=[];$proposals=[];$counts=[];
        foreach($cards as $key=>$card)$index[self::code($card['sku'])][]=$key;
        foreach($permitted as $source=>$expected){
            $card=$cards[$source]??null;
            $rows=$byCard[$source]??[];
            if(!$card||$card['quantity']!==null||isset($protected[$source])||count($rows)!==1)continue;
            $row=$rows[0];$channel=$row['provider'];
            $gtin=InventoryProductMatch::barcode($card['barcode']);
            if(self::code($row['sku'])!==self::code($card['sku']))continue;
            $ev=json_decode($row['evidence'],true,64,JSON_THROW_ON_ERROR);
            if(!self::current($row,$ev,$cuts)||InventoryProductMatch::barcode($ev['barcode']??'')!==$gtin)continue;
            $reference='';
            if($gtin===''){
                // A merchant barcode must agree literally across sources. It is never treated as a GTIN.
                $reference=$ev['pttEan']??'';
                if($channel!=='PTT AVM'||$card['barcode']!==''||($cards[$expected]['barcode']??null)!==''
                    ||!is_string($reference)||!preg_match('/^[A-Z0-9]{8,32}$/D',$reference)
                    ||trim($reference,'0')===''||($ev['sourceBarcode']??$reference)!==$reference)continue;
            }
            $base=self::source($row,$ev,$gtin,$reference);
            if($base===null||($index[$base]??[])!==[$expected]||isset($protected[$expected]['blocked'])
                ||($categories[$source]??'')!==($categories[$expected]??'')
                ||InventoryProductMatch::barcode($cards[$expected]['barcode'])!==$gtin)continue;
            $verified=false;
            foreach($byCard[$expected]??[] as $other){
                $proof=json_decode($other['evidence'],true,64,JSON_THROW_ON_ERROR);
                if($other['provider']===$channel)continue 2;
                if(self::code($other['sku'])!==$base)continue;
                $current=self::current($other,$proof,$cuts);
                if($gtin===''){
                    foreach(['barcode','metadataBarcode','sourceBarcode'] as $field){
                        $value=$proof[$field]??'';
                        if($value==='')continue;
                        if($value!==$reference)continue 3;
                        if($current)$verified=true;
                    }
                    $seller=$sellerProof[$source]??null;
                    if($current&&$other['provider']==='Hepsiburada'&&$seller
                        &&$other['sku']===($seller['sku']??null)&&!empty($proof['sourceCatalogId'])
                        &&$proof['sourceCatalogId']===($seller['hbSku']??null)&&$reference===($seller['barcode']??null))$verified=true;
                    continue;
                }
                if(!$current)continue;
                foreach(['barcode','metadataBarcode','sourceBarcode'] as $field){
                    $ref=InventoryProductMatch::barcode($proof[$field]??'');
                    if($ref==='')continue;
                    if($ref!==$gtin)continue 3;
                    $verified=true;
                }
            }
            if(!$verified)continue;
            $proposals[$source]=$expected;
            $counts[$channel][$expected]=($counts[$channel][$expected]??0)+1;
        }
        foreach($proposals as $source=>$target){
            if(isset($proposals[$target])||$counts[$byCard[$source][0]['provider']][$target]!==1)unset($proposals[$source]);
        }
        return $proposals;
    }

    private static function current(array $row,array $ev,array $cuts):bool
    {
        $start=$cuts[$row['provider']]??null;
        return $start!==null&&strtotime($row['observed_at'])>=max($start,time()-1800)
            &&!empty($ev['identityVerified'])&&empty($ev['catalogRemoved'])&&empty($ev['deleted'])&&empty($ev['barcodeConflict']);
    }
}

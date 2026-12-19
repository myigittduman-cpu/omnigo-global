<?php
declare(strict_types=1);
namespace Omnigo;

/** Corroborate an idefix offer against a verified card without changing its seller code. */
final class InventoryIdefixCatalogueAlignment
{
    public static function plans(array $cards,array $offers,array $cutoffs,array $protected):array
    {
        $codes=[];$gtinCards=[];
        foreach($cards as $key=>$card){
            $codes[InventoryLiveSkuIdentity::normalize($card['sku'])][]=$key;
            $gtin=InventoryProductMatch::barcode($card['barcode']);
            if($gtin!=='')$gtinCards[$gtin][]=$key;
        }
        $plans=[];
        foreach($offers as $source=>$listings){
            if(!isset($cards[$source])||isset($protected[$source])||$cards[$source]['quantity']!==null||count($listings)!==1)continue;
            $listing=$listings[0];
            if($listing['provider']!=='idefix'||!self::fresh($listing,$cutoffs))continue;
            $proof=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            $model=InventoryLiveSkuIdentity::normalize((string)($proof['model']??''));
            $barcode=self::identifier($proof);
            $modelSku=InventoryLiveSkuIdentity::normalize($listing['sku']);
            if($barcode===''||empty($proof['identityVerified'])||!empty($proof['catalogRemoved'])||!empty($proof['deleted'])||$modelSku===''
                ||$modelSku!==InventoryLiveSkuIdentity::normalize($cards[$source]['sku']))continue;
            if($model!==''){
                $sourceTitle=(string)($proof['sourceTitle']??'');
                $targetCode=$model;
                if(!isset($codes[$model])&&preg_match('/\bTEKA\b/u',InventoryProductMatch::name($sourceTitle))
                    &&preg_match('/^(?:ANK TEKA )?([0-9]{8,12})$/D',$model,$part))
                    $targetCode='FA'.$part[1];
                $matches=$codes[$targetCode]??[];
                $target=count($matches)===1?$matches[0]:null;
                if($target!==null&&$target!==$source&&!isset($protected[$target]['blocked'])
                    &&self::corroborated($offers[$target]??[],$cutoffs,$targetCode,$barcode,$sourceTitle,$targetCode!==$model)){
                    $plans[$source]=['listing'=>$listing['listing_key'],'target'=>$target,'sku'=>$modelSku,'model'=>$model,'barcode'=>$barcode];
                    continue;
                }
            }
            $gtin=InventoryProductMatch::barcode($modelSku);
            $sourceBarcode=InventoryBarcodeIdentity::barcode($proof['sourceBarcode']??null);
            if($gtin!==''&&InventoryProductMatch::barcode($sourceBarcode)===$gtin
                &&$listing['remote_id']===$sourceBarcode&&count($gtinCards[$gtin]??[])===2
                &&in_array($source,$gtinCards[$gtin],true)){
                [$first,$second]=$gtinCards[$gtin];
                $target=$first===$source?$second:$first;
                $targetCode=InventoryLiveSkuIdentity::normalize($cards[$target]['sku']);
                if($targetCode!==''&&InventoryProductMatch::barcode($targetCode)===''&&!isset($protected[$target]['blocked'])
                    &&self::corroboratedGtin($offers[$target]??[],$cutoffs,$targetCode,$barcode)){
                    $plans[$source]=['listing'=>$listing['listing_key'],'target'=>$target,'sku'=>$modelSku,
                        'model'=>$model,'barcode'=>$barcode,'exactGtin'=>true];
                }
            }
        }
        $byTarget=array_count_values(array_column($plans,'target'));
        return array_filter($plans,static fn(array $plan):bool=>$byTarget[$plan['target']]===1&&!isset($plans[$plan['target']]));
    }

    private static function fresh(array $listing,array $cutoffs):bool
    {
        $cutoff=$cutoffs[$listing['provider']]??null;
        return $cutoff!==null&&strtotime($listing['observed_at'])>=max($cutoff,time()-1800);
    }

    private static function identifier(array $proof):string
    {
        foreach(['sourceBarcode','barcode','metadataBarcode'] as $field){
            $barcode=InventoryBarcodeIdentity::barcode($proof[$field]??null);
            if($barcode!=='')return InventoryBarcodeIdentity::code($barcode);
        }
        return '';
    }

    private static function corroboratedGtin(array $listings,array $cutoffs,string $sku,string $barcode):bool
    {
        $exact=false;
        foreach($listings as $listing){
            if(!self::fresh($listing,$cutoffs))continue;
            $proof=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            if(!empty($proof['catalogRemoved'])||!empty($proof['deleted']))continue;
            if($listing['provider']==='idefix')return false;
            if(empty($proof['identityVerified']))continue;
            $other=self::identifier($proof);
            if(!str_starts_with($other,'gtin:'))continue;
            if($other!==$barcode)return false;
            if(InventoryLiveSkuIdentity::normalize($listing['sku'])===$sku)$exact=true;
        }
        return $exact;
    }

    private static function corroborated(array $listings,array $cutoffs,string $model,string $barcode,string $sourceTitle,bool $expandedCode):bool
    {
        $channels=[];$sameTitle=false;
        $name=InventoryProductMatch::name($sourceTitle);
        foreach($listings as $listing){
            if(!self::fresh($listing,$cutoffs))continue;
            if($listing['provider']==='idefix')return false;
            if(InventoryLiveSkuIdentity::normalize($listing['sku'])!==$model)continue;
            $proof=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            if(empty($proof['identityVerified']))continue;
            $other=self::identifier($proof);
            if($other==='')continue;
            if($other!==$barcode)return false;
            $channels[$listing['provider']]=true;
            foreach(['sourceTitle','metadataTitle'] as $field){
                $sameTitle=$sameTitle||($name!==''&&$name===InventoryProductMatch::name((string)($proof[$field]??'')));
            }
        }
        if($expandedCode)return $sameTitle&&str_starts_with($barcode,'gtin:')&&count($channels)>=2;
        return $channels&&(str_starts_with($barcode,'gtin:')||count($channels)>=2||$sameTitle);
    }
}

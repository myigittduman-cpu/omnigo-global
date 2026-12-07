<?php
declare(strict_types=1);
namespace Omnigo;

/** An idefix model code alone cannot establish which sellable variant an offer belongs to. */
final class InventoryIdefixCatalogueAlignment
{
    public static function plans(array $cards,array $offers,array $cutoffs,array $protected):array
    {
        $codes=[];
        foreach($cards as $key=>$card)$codes[InventoryLiveSkuIdentity::normalize($card['sku'])][]=$key;
        $plans=[];
        foreach($offers as $source=>$listings){
            if(!isset($cards[$source])||isset($protected[$source])||$cards[$source]['quantity']!==null||count($listings)!==1)continue;
            $listing=$listings[0];
            if($listing['provider']!=='idefix'||!self::fresh($listing,$cutoffs))continue;
            $proof=json_decode($listing['evidence'],true,32,JSON_THROW_ON_ERROR);
            $model=InventoryLiveSkuIdentity::normalize((string)($proof['model']??''));
            $barcode=self::identifier($proof);
            if($model===''||$barcode===''||empty($proof['identityVerified'])||count($codes[$model]??[])!==1)continue;
            $target=$codes[$model][0];
            if($target===$source||isset($protected[$target]['blocked']))continue;
            $modelSku=InventoryLiveSkuIdentity::normalize($listing['sku']);
            if($modelSku===''||$modelSku!==InventoryLiveSkuIdentity::normalize($cards[$source]['sku']))continue;
            if(!self::corroborated($offers[$target]??[],$cutoffs,$model,$barcode,(string)($proof['sourceTitle']??'')))continue;
            $plans[$source]=['listing'=>$listing['listing_key'],'target'=>$target,'sku'=>$modelSku,'model'=>$model,'barcode'=>$barcode];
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

    private static function corroborated(array $listings,array $cutoffs,string $model,string $barcode,string $sourceTitle):bool
    {
        $channels=[];$sameTitle=false;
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
            $name=InventoryProductMatch::name($sourceTitle);
            $sameTitle=$sameTitle||($name!==''&&$name===InventoryProductMatch::name((string)($proof['sourceTitle']??'')));
        }
        return $channels&&(str_starts_with($barcode,'gtin:')||count($channels)>=2||$sameTitle);
    }
}

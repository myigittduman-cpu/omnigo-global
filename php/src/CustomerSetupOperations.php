<?php
declare(strict_types=1);
namespace Omnigo;

/** Setup preferences never authorize a provider connection or start a transfer. */
final class CustomerSetupOperations
{
    public const STOCK_SOURCE='stockSourceModel';
    public const SERVICES='servicePreferences';
    private const MODES=['manual'=>'store','marketplace'=>'marketplace','omnigo'=>'store','parasut'=>'marketplace'];
    private const OPTIONS=[
        'price'=>['external','omnigo'],
        'invoice'=>['manual','accounting'],
        'shipping'=>['marketplace','manual','carrier'],
    ];

    public static function validate(mixed $model,mixed $services):array
    {
        // Earlier portal builds send only the model and API callers may omit both fields.
        if($services===null&&in_array($model,[null,'standard','parasut'],true)){
            return $model===null?[]:[self::STOCK_SOURCE=>$model];
        }
        if(!is_string($model)||!isset(self::MODES[$model]))Http::fail(400,'Stok kaynağı modelini seçin.');
        if($services instanceof \stdClass)$services=(array)$services;
        $fulfillment=null;
        if(is_array($services)&&array_key_exists('fulfillment',$services)){
            $fulfillment=$services['fulfillment'];
            unset($services['fulfillment']);
            if(!in_array($fulfillment,['own','carrier'],true)
                ||($fulfillment==='own')!== (($services['shipping']??null)==='manual'))
                Http::fail(400,'Sevkiyat modeliyle kargo tercihi uyuşmuyor.');
        }
        if(!is_array($services)||count($services)!==count(self::OPTIONS))
            Http::fail(400,'Fiyat, fatura ve kargo tercihlerini ayrı ayrı seçin.');
        $choices=[];
        foreach(self::OPTIONS as $key=>$allowed){
            $choice=$services[$key]??null;
            if(!in_array($choice,$allowed,true))Http::fail(400,'Fiyat, fatura ve kargo tercihlerini kontrol edin.');
            $choices[$key]=$choice;
        }
        if($fulfillment!==null)$choices['fulfillment']=$fulfillment;
        return [self::STOCK_SOURCE=>$model,self::SERVICES=>$choices];
    }

    public static function initialInventory(array $choices):?array
    {
        if(!isset($choices[self::SERVICES]))return null;
        return ['mode'=>self::MODES[$choices[self::STOCK_SOURCE]]];
    }
}

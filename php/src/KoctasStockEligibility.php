<?php
declare(strict_types=1);
namespace Omnigo;

/** Kapalı mağazanın fiyatı güncellenebilir; bu kontrol mağazayı/ilanı açma yetkisi vermez. */
final class KoctasStockEligibility
{
    public static function canWrite(array $offer):bool
    {
        if(($offer['active']??null)===true)return true;
        $reasons=$offer['inactivity_reasons']??null;
        if(is_array($reasons)&&array_filter($reasons,static fn($reason)=>!is_string($reason)))return false;
        if(($offer['active']??null)!==false||!is_array($reasons)||!array_is_list($reasons)||!$reasons||array_diff($reasons,['SHOP_NOT_OPEN','ZERO_QUANTITY']))return false;
        return !in_array('ZERO_QUANTITY',$reasons,true)||($offer['quantity']??null)===0;
    }
}

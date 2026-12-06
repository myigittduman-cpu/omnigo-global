<?php
declare(strict_types=1);
namespace Omnigo;

/** Read an explicit TRY catalogue price; omit unknown amounts and unverified discounts. */
final class InventoryCatalogOfferPrice
{
    public static function extract(string $provider, array $row): ?int
    {
        $currency = $row['currencyType'] ?? $row['currency_iso_code'] ?? 'TRY';
        if (!is_string($currency) || !in_array(strtoupper(trim($currency)), ['TRY','TL','₺'], true)) return null;
        $value = match ($provider) {
            'n11', 'pazarama' => $row['salePrice'] ?? null,
            'idefix', 'hepsiburada', 'koctas' => $row['price'] ?? null,
            'mediamarkt' => ($row['currency_iso_code']??null)==='TRY'?($row['price']??null):null,
            'pttavm' => self::pttavm($row),
            'ciceksepeti' => $row['salesPrice'] ?? $row['totalPrice'] ?? $row['TotalPrice'] ?? null,
            default => null,
        };
        if (!is_numeric($value)) return null;
        $cents = round((float)$value * 100);
        return $cents > 0 && $cents <= 100000000000 ? (int)$cents : null;
    }
    private static function pttavm(array $row): mixed
    {
        if(!empty($row['iskonto'])&&(!is_numeric($row['iskonto'])||(float)$row['iskonto']!==0.0))return null;
        $gross=$row['kdVli']??null;
        if(is_numeric($gross)&&(float)$gross>0)return $gross;
        if($gross!==null&&(!is_numeric($gross)||(float)$gross!==0.0))return null;
        $net=$row['kdVsiz']??null;$vat=$row['kdvOran']??null;
        if(!is_numeric($net)||(float)$net<=0||!is_numeric($vat)||(float)$vat<0||(float)$vat>100)return null;
        // Kaynak KDV hariç fiyat üç ondalıklı olabilir; yalnız son tutar kuruşa yuvarlanır.
        return (float)$net*(1+(float)$vat/100);
    }
}

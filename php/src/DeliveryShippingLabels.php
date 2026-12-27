<?php
declare(strict_types=1);
namespace Omnigo;

/** Package-level shipping references only. Product EANs and order identifiers are never label values. */
final class DeliveryShippingLabels
{
    public static function usesCarrierLabels(Database $db, int $company): bool
    {
        $fulfillment=CustomerBranding::fulfillmentColumn($db);
        $row=$db->one("SELECT c.name,$fulfillment AS fulfillment FROM companies c LEFT JOIN company_profiles p ON p.company_id=c.id WHERE c.id=?",[$company]);
        if(in_array($row['fulfillment']??null,['own','carrier'],true))return $row['fulfillment']==='carrier';
        return in_array($row['name'] ?? null, ['FIESTA ANKASTRE', 'TERZİOĞLU SHOP'], true);
    }

    public static function code(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_int($raw)) return null;
        $value = (string)$raw;
        if (!preg_match('/^(?=[A-Za-z0-9._-]*[0-9])[A-Za-z0-9][A-Za-z0-9._-]{0,47}$/D', $value)) return null;
        return preg_match('/^0+$/D', $value) ? null : $value;
    }

    public static function forProduct(array $order, array $product, bool $includeCarrier=false): array
    {
        $details = $order['details'] ?? [];
        $unit = $order['trendyolSourceItems'][$product['lineId'] ?? ''] ?? [];
        $amazon=$details['amazonLabels'][$product['lineId']??'']??[];
        [$package, $code] = match ($order['provider']) {
            AmazonOrderDelivery::PROVIDER => $includeCarrier?[$amazon['packageId']??'', $amazon['value']??null]:['',null],
            'Hepsiburada' => [$details['labelPackageId'] ?? '', $details['shippingBarcode'] ?? null],
            'Trendyol' => [$unit['package'] ?? '', $unit['trackingNumber'] ?? null],
            'n11' => [$details['packageId'] ?? '', $details['trackingNumber'] ?? null],
            'PTT AVM' => ['', $details['trackingNumber'] ?? null],
            'Pazarama' => ['', $product['shippingBarcode'] ?? null],
            'idefix', 'Koçtaş' => $includeCarrier?[$details['packageId']??'', $details['trackingNumber']??null]:['',null],
            default => ['', null],
        };
        $label=['packageId'=>(string)$package, 'value'=>self::code($code), 'format'=>'CODE128'];
        if(!$includeCarrier)return $label;
        $carrier=match($order['provider']){
            AmazonOrderDelivery::PROVIDER=>$amazon['carrier']??'',
            'Trendyol'=>$unit['cargoCompany']??'',
            'Pazarama'=>self::carrier($product['cargoCompany']??'')?:($details['cargoCompany']??''),
            default=>$details['cargoCompany']??'',
        };
        $carrier=self::carrier($carrier);
        return $carrier===''?$label:[...$label,'carrier'=>$carrier];
    }

    public static function carrier(mixed $value): string
    {
        if(is_array($value))$value=$value['name']??'';
        return is_string($value)?DeliveryMapper::text($value,100):'';
    }

    public static function identity(array $label): array
    {
        return array_intersect_key($label,array_flip(['packageId','value','format']));
    }

    /** Merge only inside the same company's order, marketplace and delivery address. */
    public static function merge(array $labels): array
    {
        $packages = [];
        $owners = [];
        $carrierConflicts=[];
        foreach ($labels as $label) {
            $id = $label['packageId'];
            $code = $label['value'];
            $key = $id === '' ? 'code:'.($code??($label['carrier']??'')) : 'id:'.$id;
            if (!isset($packages[$key])) {
                $packages[$key] = $label;
            } elseif ($packages[$key]['value'] !== $code) {
                $packages[$key]['value'] = null;
            }
            $carrier=$label['carrier']??'';
            $previousCarrier=$packages[$key]['carrier']??'';
            if($carrier!==''&&$previousCarrier!==''&&mb_strtolower($carrier)!==mb_strtolower($previousCarrier)){
                $carrierConflicts[$key]=true;
                unset($packages[$key]['carrier']);
            }elseif($carrier!==''&&!isset($carrierConflicts[$key]))$packages[$key]['carrier']=$carrier;
            if ($id !== '' && $code !== null) $owners['code:'.$code][$key] = true;
        }
        foreach ($owners as $ids) {
            if (count($ids) < 2) continue;
            foreach (array_keys($ids) as $key) $packages[$key]['value'] = null;
        }
        ksort($packages, SORT_STRING);
        return array_values($packages);
    }
}

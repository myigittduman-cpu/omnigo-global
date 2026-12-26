<?php
declare(strict_types=1);
namespace Omnigo;

/** Billing-cycle evidence only. Tax-inclusive and tax-exclusive figures must never be added together. */
final class MiraklFinanceSummary
{
    private const PAIRED = [
        'commissions'=>'Komisyonlar',
        'fee'=>'Ücretler',
        'fee_operator_remitted'=>'Pazaryerinin aktardığı ücretler',
        'mirakl_ads_credit'=>'Mirakl reklam alacağı',
        'mirakl_ads_debit'=>'Mirakl reklam borcu',
        'non_payable_orders'=>'Ödemeye dahil olmayan siparişler',
        'operator_paid_shipping_charges'=>'Pazaryerinin ödediği kargo ücretleri',
        'other_credits'=>'Diğer alacaklar',
        'other_invoices'=>'Diğer faturalar',
        'payable_orders'=>'Ödemeye dahil siparişler',
        'refund_commissions'=>'Komisyon iadeleri',
        'refund_fee'=>'Ücret iadeleri',
        'refund_fee_operator_remitted'=>'Pazaryerinin aktardığı ücretlerin iadeleri',
        'refund_non_payable_orders'=>'Ödemeye dahil olmayan siparişlerin iadeleri',
        'refund_operator_paid_shipping_charges'=>'Pazaryerinin ödediği kargo ücretlerinin iadeleri',
        'refund_orders'=>'Sipariş iadeleri',
        'refund_payable_orders'=>'Ödemeye dahil siparişlerin iadeleri',
        'seller_fees_on_orders'=>'Siparişlere ait satıcı ücretleri',
        'seller_penalty_fees'=>'Satıcı cezaları',
        'subscription'=>'Abonelik ücretleri',
    ];

    /** @return array<string,string> */
    public static function labels(): array
    {
        static $labels = [];
        if ($labels) return $labels;
        foreach (self::PAIRED as $name=>$label) {
            $labels['total_'.$name.'_excl_tax'] = $label.' (vergi hariç)';
            $labels['total_'.$name.'_incl_tax'] = $label.' (vergi dahil)';
        }
        $labels += [
            'total_operator_remitted_taxes'=>'Pazaryerinin aktardığı vergiler',
            'total_purchase_taxes'=>'Alış vergileri',
            'total_refund_operator_remitted_taxes'=>'Pazaryerinin aktardığı vergilerin iadeleri',
            'total_refund_purchase_taxes'=>'Alış vergisi iadeleri',
        ];
        ksort($labels);
        return $labels;
    }

    /** Reject conflicting identities even if the response has no summary. */
    public static function matchesShop(array $cycle, int|string $shopId): bool
    {
        if (!preg_match('/^[1-9][0-9]*$/D',(string)$shopId)) throw new SyncFailure(403);
        $nested = $cycle['shop']['shop_id'] ?? null;
        foreach ([$cycle['shop_id'] ?? null, $nested] as $id) {
            if ($id === null) continue;
            if ((!is_string($id) && !is_int($id)) || (string)$id !== (string)$shopId) throw new SyncFailure(403);
        }
        return $nested !== null;
    }

    /** A missing component in any cycle prevents claiming a complete total for that day. */
    public static function daily(array $entries): array
    {
        $days = [];
        $empty = array_fill_keys(array_keys(self::labels()),0);
        foreach ($entries as $entry) {
            $date = $entry['transactionDate'];
            $days[$date] ??= $empty;
            foreach ($empty as $field=>$_) {
                $value = $entry['billingSummary'][$field] ?? null;
                $days[$date][$field] = is_int($value) && $days[$date][$field] !== null
                    ? $days[$date][$field] + $value : null;
            }
        }
        ksort($days);
        return $days;
    }
}

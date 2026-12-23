<?php
declare(strict_types=1);
namespace Omnigo;

/** Compare a verified competing offer with a per-unit net margin floor, without writing prices. */
final class MarketplacePricingPreview
{
    private const MAX_AGE_SECONDS = 900;
    private const MAX_CENTS = 10_000_000_000;
    private const SCALE = 10_000;

    /**
     * Input must come from trusted store policy, cost records and marketplace adapters.
     * Both offers are TRY including VAT. Costs are net and commission is based on gross sales.
     * @return array{status:string,suggestedGrossCents:?int,minimumGrossCents:?int,canSend:false}
     */
    public static function quote(array $listing, array $competitor, array $rule, int $now): array
    {
        if (($listing['priceOwner'] ?? null) !== 'omnigo' || !empty($listing['externalStockOwner'])) {
            return self::hold('external_or_unknown_owner');
        }
        if (!is_int($listing['companyId'] ?? null) || $listing['companyId'] < 1) {
            return self::hold('unverified_scope');
        }
        foreach (['companyId', 'provider', 'productKey'] as $key) {
            $value = $listing[$key] ?? null;
            if (($key !== 'companyId' && (!is_string($value) || trim($value) === ''))
                || $value !== ($competitor[$key] ?? null) || $value !== ($rule[$key] ?? null)) {
                return self::hold('unverified_scope');
            }
        }
        foreach ([$listing, $competitor] as $offer) {
            if (($offer['identityVerified'] ?? null) !== true || ($offer['active'] ?? null) !== true
                || !is_string($offer['sellerId'] ?? null) || trim($offer['sellerId']) === '') {
                return self::hold('unverified_offer');
            }
            $observed = $offer['observedAt'] ?? null;
            if (!is_int($observed) || $observed <= 0 || $observed > $now || $now - $observed > self::MAX_AGE_SECONDS) {
                return self::hold('stale_offer');
            }
            if (($offer['currency'] ?? null) !== 'TRY' || ($offer['taxBasis'] ?? null) !== 'gross'
                || ($offer['salesVatBasisPoints'] ?? null) !== ($rule['salesVatBasisPoints'] ?? null)) {
                return self::hold('incompatible_basis');
            }
            $price = $offer['priceGrossCents'] ?? null;
            if (!is_int($price) || $price < 1 || $price > self::MAX_CENTS) {
                return self::hold('invalid_price');
            }
        }
        if (strcasecmp(trim($listing['sellerId']), trim($competitor['sellerId'])) === 0) {
            return self::hold('own_offer');
        }
        $cost = $rule['unitCostNetCents'] ?? null;
        if (($rule['costsVerified'] ?? null) !== true || ($rule['currency'] ?? null) !== 'TRY'
            || ($rule['costTaxBasis'] ?? null) !== 'net' || !is_int($cost) || $cost <= 0
            || !is_int($rule['targetNetMarginBasisPoints'] ?? null) || $rule['targetNetMarginBasisPoints'] <= 0
            || (array_key_exists('roundUpCents', $rule) && $rule['roundUpCents'] === null)) {
            return self::hold('unverified_costs_or_margin');
        }
        try {
            $floor = InventoryChannelPricePreview::quote($cost, $rule);
        } catch (\DomainException | \InvalidArgumentException) {
            return self::hold('invalid_rule');
        }
        $minimum = $floor['priceGrossCents'];
        $step = $rule['roundUpCents'] ?? 1;
        // Match the cheaper price, raising only when the margin floor requires it.
        $target = intdiv($competitor['priceGrossCents'] + $step - 1, $step) * $step;
        $price = max($minimum, min($listing['priceGrossCents'], $target));
        // Check the actual rounded amounts. A one-cent change can alter the commission.
        $factor = self::SCALE + $rule['salesVatBasisPoints'];
        $net = intdiv($price * self::SCALE + intdiv($factor, 2), $factor);
        $profit = $net - $floor['fixedNetCostsCents']
            - ProfitabilityCommission::amount($price, $rule['effectiveCommissionBasisPoints']);
        if ($net <= 0 || $profit * self::SCALE < $net * $rule['targetNetMarginBasisPoints']) {
            return self::hold('margin_not_met');
        }
        return [
            'status' => $price === $listing['priceGrossCents'] ? 'unchanged' : 'preview',
            'suggestedGrossCents' => $price,
            'minimumGrossCents' => $minimum,
            'canSend' => false,
        ];
    }

    private static function hold(string $status): array
    {
        return ['status'=>$status, 'suggestedGrossCents'=>null, 'minimumGrossCents'=>null, 'canSend'=>false];
    }
}

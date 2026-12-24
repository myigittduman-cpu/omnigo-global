<?php
declare(strict_types=1);
namespace Omnigo;

/** Read-only analysis of a single product in a seller-scoped TRY response. */
final class CompetitorOfferSummary
{
    /**
     * Use the requested barcode (Trendyol), HB SKU, seller SKU (Amazon) or Mirakl product SKU.
     * Never combine responses from different shops. Prices exclude shipping.
     * @return array{offers:list<array{priceCents:int,rank:?int,sellerName:?string,identity:string,relationship:string,isBuyBoxWinner:?bool}>,
     *               lowestCompetitorCents:?int,singleSeller?:true,ownRank:?int,ownBuyBoxWinner:?bool,autoPricingAllowed:false}
     */
    public static function summarize(
        string $provider,
        array $response,
        string $productId,
        ?string $ownSellerId = null,
        ?string $ownSellerName = null,
        ?string $accountName = null
    ): array {
        $productId = trim($productId);
        if ($productId === '') throw new \InvalidArgumentException('Missing product identifier.');
        $ownSellerId = self::sellerId($provider, $ownSellerId);
        $ownSellerName = self::label($ownSellerName);
        $ownRank = null;
        $ownWinner = null;
        $offers = [];
        $lowest = null;
        $single = false;
        $rows = self::rows($provider, $response, $productId, $ownRank, $single);
        $verifiedOwn = false;
        $anchor = self::label($accountName);
        $field = $provider === 'hepsiburada' ? 'merchantName' : 'shop_name';
        $matched = 0;
        if ($anchor !== null && $ownSellerId !== null && !str_contains($anchor, '*')
            && in_array($provider, ['hepsiburada','koctas','teknosa','mediamarkt'], true)) {
            foreach ($rows as $row) {
                if (self::label($row[$field] ?? null) !== $anchor) continue;
                $id = $row[$provider === 'hepsiburada' ? 'merchantId' : 'shop_id'] ?? null;
                if (($id !== null && self::sellerId($provider, $id) !== $ownSellerId)
                    || !self::available($row) || self::cents($row['price'] ?? null) === null) {
                    $matched = 0;
                    break;
                }
                ++$matched;
            }
        }
        foreach ($rows as $row) {
            $price = self::cents($row['price'] ?? null);
            if ($price === null || !self::available($row)) continue;

            $sellerId = self::sellerId($provider, match ($provider) {
                'amazontr' => $row['SellerId'] ?? null,
                'hepsiburada' => $row['merchantId'] ?? null,
                'trendyol' => null,
                default => $row['shop_id'] ?? null,
            });
            $name = self::label($row['shop_name'] ?? $row['merchantName'] ?? null);
            $rank = self::rank($row['rank'] ?? null);
            $comparable = $sellerId !== null && $ownSellerId !== null;
            $mine = in_array($provider, ['amazontr','trendyol'], true) ? ($row['MyOffer'] ?? null) : null;
            $winner = $provider === 'amazontr' && is_bool($row['IsBuyBoxWinner'] ?? null)
                ? $row['IsBuyBoxWinner'] : null;
            $sameSeller = $comparable && $sellerId === $ownSellerId;
            // Require a unique account offer on this exact product. Anonymous offers remain uncertain.
            if ($matched === 1 && !$comparable && $name !== null && !str_contains($name, '*')
                && !isset($row['shop_id']) && !isset($row['merchantId'])) {
                if (strcasecmp($name, $anchor) === 0) {
                    $verifiedOwn = true;
                    if ($rank !== null) $ownRank = $rank;
                    continue;
                }
                if (self::label($row[$field] ?? null) === $name) $mine = false;
            }
            $conflict = $comparable && is_bool($mine) && $sameSeller !== $mine;
            if (!$conflict && ($sameSeller || $mine === true)) $verifiedOwn = true;
            // Matching names alone may hide an offer, but never establish a competitor.
            if ($mine === true || $sameSeller
                || (!$comparable && $name !== null && $ownSellerName !== null && strcasecmp($name, $ownSellerName) === 0)) {
                if ($rank !== null && ($comparable || $mine === true)) $ownRank = $rank;
                if (!$conflict && ($mine === true || $sameSeller) && $winner !== null) {
                    $ownWinner = $ownWinner === true || $winner;
                }
                continue;
            }
            $competitor = $mine === false || $comparable;
            if ($competitor) $lowest = min($lowest ?? $price, $price);
            $offers[] = [
                'priceCents' => $price, 'rank' => $rank, 'sellerName' => $name,
                'identity' => $sellerId !== null ? 'identified' : ($name === null ? 'anonymous' : 'named'),
                'relationship' => $competitor ? 'competitor' : 'uncertain',
                'isBuyBoxWinner' => $competitor ? $winner : null,
            ];
        }
        $solo = $single && $verifiedOwn && !$offers && ($ownRank === null || $ownRank === 1) && $ownWinner !== false;
        return ($solo ? ['singleSeller' => true] : []) + ['offers' => $offers, 'lowestCompetitorCents' => $lowest,
            'ownRank' => $ownRank, 'ownBuyBoxWinner' => $ownWinner, 'autoPricingAllowed' => false];
    }

    private static function rows(string $provider, array $response, string $product, ?int &$ownRank, bool &$single): array
    {
        if ($provider === 'amazontr') {
            // The getListingOffers endpoint is scoped to the requested seller SKU.
            $payload = $response['payload'] ?? [];
            if (!is_array($payload) || ($payload['status'] ?? 'Success') !== 'Success'
                || ($payload['Identifier']['MarketplaceId'] ?? 'A33AVAJ2PDY3EV') !== 'A33AVAJ2PDY3EV') return [];
            foreach ([$payload['SKU'] ?? null, $payload['Identifier']['SellerSKU'] ?? null] as $sku) {
                if ($sku !== null && self::label($sku) !== $product) return [];
            }
            $rows = [];
            $single = ($payload['Summary']['TotalOfferCount'] ?? null) === 1
                && is_array($payload['Offers'] ?? null) && count($payload['Offers']) === 1;
            foreach (self::records($payload['Offers'] ?? null) as $offer) {
                if (($offer['ListingPrice']['CurrencyCode'] ?? null) !== 'TRY') continue;
                $rows[] = ['price' => $offer['ListingPrice']['Amount'] ?? null] + $offer;
            }
            return $rows;
        }

        [$group, $field] = match ($provider) {
            'trendyol' => ['buyboxInfo', 'barcode'],
            'hepsiburada' => ['variants', 'sku'],
            'koctas', 'teknosa', 'mediamarkt' => ['products', 'product_sku'],
            default => throw new \InvalidArgumentException('Unsupported offer provider.'),
        };
        $match = null;
        foreach (self::records($response[$group] ?? null) as $entry) {
            if (self::label($entry[$field] ?? null) !== $product) continue;
            if ($match !== null) return []; // Ambiguous product response.
            $match = $entry;
        }
        if ($match === null || !self::available($match)) return [];
        if ($provider === 'trendyol') {
            $ownRank = self::rank($match['buyboxOrder'] ?? null);
            $single = $ownRank === 1 && ($match['hasMultipleSeller'] ?? null) === false
                && !isset($match['secondBuyboxPrice']) && !isset($match['thirdBuyboxPrice']);
            $rows = [];
            foreach ([1 => 'buyboxPrice', 2 => 'secondBuyboxPrice', 3 => 'thirdBuyboxPrice'] as $rank => $field) {
                $rows[] = ['rank' => $rank, 'price' => $match[$field] ?? null,
                    'MyOffer' => $ownRank === null ? null : $rank === $ownRank];
            }
            return $rows;
        }
        // Count raw rows before filtering out invalid or anonymous offers.
        $raw = $match[$provider === 'hepsiburada' ? 'buyboxOrders' : 'offers'] ?? null;
        $single = is_array($raw) && count($raw) === 1 && ($match['totalCount'] ?? 1) === 1
            && ($match['hasMultipleSeller'] ?? false) === false && empty($response['next_page_token']);
        if ($provider === 'hepsiburada') return self::records($match['buyboxOrders'] ?? null);
        return array_filter(self::records($match['offers'] ?? null), static fn(array $o): bool =>
            ($o['active'] ?? null) === true && ($o['currency_iso_code'] ?? null) === 'TRY');
    }

    private static function available(array $row): bool
    {
        foreach (['active', 'isActive', 'isSalable'] as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== true) return false;
        }
        if (isset($row['quantity']) && (!is_numeric($row['quantity']) || $row['quantity'] <= 0)) return false;
        foreach (['currency', 'currencyType', 'currency_iso_code', 'currencyCode'] as $key) {
            if (array_key_exists($key, $row) && !in_array($row[$key], ['TRY', 'TL', '₺'], true)) return false;
        }
        return true;
    }

    private static function records(mixed $rows): array
    {
        return is_array($rows) && array_is_list($rows) ? array_filter($rows, 'is_array') : [];
    }

    private static function label(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) return null;
        $text = trim((string)$value);
        return $text === '' ? null : $text;
    }

    private static function sellerId(string $provider, mixed $value): ?string
    {
        $id = self::label($value);
        if ($id === null || $id === '0') return null;
        $pattern = in_array($provider, ['koctas','teknosa','mediamarkt'], true)
            ? '/^[1-9][0-9]*$/D' : '/^[a-zA-Z0-9-]+$/D';
        if (!preg_match($pattern, $id)) return null;
        return $provider === 'hepsiburada' ? strtolower($id) : $id;
    }

    private static function rank(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) return null;
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private static function cents(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value) && !is_float($value)) return null;
        if (!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2})0*)?$/D', (string)$value, $parts)) return null;
        $cents = (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
        return $cents > 0 && $cents <= 100000000000 ? $cents : null;
    }
}

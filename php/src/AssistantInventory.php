<?php
declare(strict_types=1);

namespace Omnigo;

/** Read-only facts for the assistant. No model-generated values enter stock or price commands. */
final class AssistantInventory
{
    public function __construct(private readonly Database $db, private readonly ?CompetitorOfferCache $offers = null) {}

    public function answer(array $user, int $company, string $intent, string $question): string
    {
        $role = $user['role'] ?? '';
        if ($company < 1 || (int)($user['id'] ?? 0) < 1 || !empty($user['websiteOnly'])
            || !in_array($role, ['admin','client'], true)
            || ($role === 'client' && (int)($user['company_id'] ?? 0) !== $company)) return '';

        try {
            if (!$this->db->one('SELECT id FROM companies WHERE id=?', [$company])) return '';
            $policy = new CustomerPermissions($this->db, $company);
            if (!$policy->allows($user, 'inventory')
                || !$policy->allows($user, 'inventory', 'viewMarketplaceStocks')
                || !$policy->allows($user, 'inventory', 'viewSales')) return '';

            if (in_array($intent, ['summary','stock'], true)) {
                if (!$policy->allows($user, 'analytics')) return '';
                $report = (new ReportStockInsights($this->db))->report($user, $company, includeZeroStock: true);
                return self::forecast($report, $intent === 'summary');
            }
            if ($policy->protectsLifecycle($user)) return '';
            if ($intent === 'price') {
                if (!$policy->allows($user, 'inventory', 'viewPurchasePrice')) return '';
                return $this->price($company, $question, $policy->allows($user, 'inventory', 'editPurchasePrice'));
            }
            if (in_array($intent, ['competitors','price_anomaly'], true)) {
                return $this->compare($company, $question, $intent === 'price_anomaly');
            }
        } catch (HttpError) {
            return '';
        } catch (\Throwable) {
            return $intent === 'summary' ? '' : 'Stok veya fiyat verisi şu anda doğrulanamadı.';
        }
        return '';
    }

    private static function forecast(array $report, bool $summary): string
    {
        $risks = [];
        $checked = 0;
        $zero = $report['zeroStock'];
        $limit = $summary ? 2 : 5;
        $prefix = $zero ? 'Stoku tükenen '.count($zero).' ürün · '.implode(', ',array_slice($zero,0,$limit)).(count($zero)>$limit?'…':'.') : '';
        foreach ($report['products'] as $product) {
            $quantity = $product['stock'];
            $sold = $product['recent'];
            if (!is_int($quantity) || $quantity <= 0 || $sold < 1) continue;
            ++$checked;
            if ($summary && $quantity > $sold) continue;
            $days = (int)ceil(7 * $quantity / $sold);
            $risks[] = [$days, $product['sku'].' ('.$quantity.' adet, ~'.$days.' gün)'];
        }
        if (!$checked) return $prefix ?: ($summary ? '' : 'Son 7 tam günün satışlarıyla eşleşen doğrulanmış stok bulunamadı.');
        sort($risks);
        $note = $report['excluded'] ? ' Eksik kanallar hariç tutulduğu için süreler uzun görünebilir.' : '';
        $items = implode(', ', array_column(array_slice($risks, 0, $limit), 1));
        $intro = $summary ? 'Bir hafta içinde tükenme riski olan '.count($risks).' ürün' : 'En erken tükenebilecek ürünler';
        return ($prefix ? $prefix."\n" : '')."Son 7 tam günün satış hızına göre incelenen $checked üründe ".($items ? $intro.' — '.$items : 'bir haftalık stok riski görülmedi').'.'.$note;
    }

    private static function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.').' TL';
    }

    private static function mentions(string $question, string $value): bool
    {
        return $value !== '' && preg_match('/(?<![\pL\pN_-])'.preg_quote($value, '/').'(?![\pL\pN_-])/iu', $question) === 1;
    }

    private function compare(int $company, string $question, bool $anomaly): string
    {
        $status = new InventoryMarketplaceStatus($this->db);
        $cache = $this->offers ?? new CompetitorOfferCache($this->db);
        $channels = (new InventoryStatusCoverage($this->db))->homeConnected($company);
        $named = array_filter($channels, static fn($name, $slug) => self::mentions($question, $name)
            || self::mentions($question, $slug), ARRAY_FILTER_USE_BOTH);
        $hits = [];
        $checked = 0;
        $partial = false;
        $remaining = 36;
        foreach ($named ?: $channels as $name) {
            if ($name === 'Shopify') continue;
            $page = 0;
            do {
                if (--$remaining < 0) {
                    $partial = true;
                    break 2;
                }
                $result = $status->products($company, ['provider'=>$name, 'page'=>$page, 'pageSize'=>100], true);
                if (!$result['ready'] || !$result['complete']) $partial = true;
                if (!$result['ready'] || $result['page'] !== $page) break;
                foreach ($cache->decorate($company, $result)['items'] as $row) {
                    $own = $row['priceCents'] ?? 0;
                    $other = $row['competitorCents'] ?? 0;
                    if ($own <= 0 || $other <= 0 || empty($row['sku'])) continue;
                    ++$checked;
                    $gap = ($own - $other) / $other;
                    if ($anomaly ? abs($gap) < 0.20 : $gap <= 0) continue;
                    $hits[] = [abs($gap), $name.' '.$row['sku'].' — satış '.self::money($own)
                        .', en düşük rakip '.self::money($other).' (%'.number_format(abs($gap)*100, 1, ',', '.')
                        .($gap > 0 ? ' yüksek' : ' düşük').')'];
                }
            } while (++$page * 100 < $result['total']);
        }
        if (!$checked) return 'Karşılaştırma için doğrulanmış güncel rakip fiyatı bulunamadı.';
        rsort($hits);
        $criterion = $anomaly ? 'rakipten en az %20 sapan' : 'rakipten pahalı';
        $result = "$checked doğrulanmış fiyat çiftinde $criterion ".count($hits).' ilan bulundu.';
        if ($partial) $result .= ' Tarama kısmi.';
        return implode("\n", [$result, ...array_column(array_slice($hits, 0, 5), 1)]);
    }

    private function price(int $company, string $question, bool $canPreview): string
    {
        preg_match_all('/[\pL\pN_-]+(?:\.[\pL\pN_-]+)*/u', $question, $matches);
        $tokens = array_unique(array_map([InventoryLiveSkuIdentity::class, 'normalize'], $matches[0]));
        if (!$tokens || count($tokens) > 100) return 'Tek bir ürünün stok kodunu yazın.';
        $marks = implode(',', array_fill(0, count($tokens), '?'));
        $primary = InventoryStockCard::primaryProductSql($this->db);
        $card = InventoryStockCard::productKeySql($this->db, 'l');
        $seller = InventorySourceStock::excludeCatalogOnlySql($this->db);
        $rows = $this->db->all("SELECT p.product_key,p.sku FROM inventory_products p
            WHERE p.company_id=? AND (UPPER(TRIM(p.sku)) IN ($marks) OR p.product_key IN (
                SELECT $card FROM inventory_listings l WHERE l.company_id=? AND l.provider<>'Shopify'
                AND l.remote_id<>'' AND l.remote_id NOT LIKE 'order-sku:%' AND $seller
                AND UPPER(TRIM(l.sku)) IN ($marks) AND JSON_EXTRACT(l.evidence,'$.identityVerified')=1
            )) AND $primary
            AND NOT EXISTS (SELECT 1 FROM inventory_removed_products r WHERE r.company_id=p.company_id AND r.product_key=p.product_key)
            LIMIT 2", [$company, ...$tokens, $company, ...$tokens]);
        if (count($rows) !== 1) return 'Tek bir görünür ürünün stok kodunu yazın.';
        $key = $rows[0]['product_key'];
        $sku = $rows[0]['sku'];
        $visible = (new InventoryRead($this->db))->productPage($company, $sku, 0, 'all', pageSize:100);
        if (!in_array($key, array_column($visible['rows'], 'product_key'), true)) return 'Stok kartı doğrulanamadı.';
        $cost = (new InventoryPurchasePrices($this->db))->forKeys($company, [$key])[$key]['purchaseNetCents'] ?? null;
        $rules = [];
        $workspace = new InventoryPricePreviewWorkspace($this->db);
        if ($canPreview && $workspace->enabled($company)) {
            $preview = $workspace->get($company, $key);
            $cost = $preview['netPurchaseCostCents'];
            $rules = $preview['rules'];
        }
        if (!$cost) return 'Kayıtlı net maliyet olmadan fiyat önerisi hesaplanamaz.';
        $channels = (new InventoryStatusCoverage($this->db))->homeConnected($company);
        $selected = array_filter($channels, static fn($label) => self::mentions($question, $label));
        $sources = InventoryStockCard::sourceKeys(CustomerSetupSelection::profile($this->db, $company), [$key]);
        if (!$sources) {
            $sources = array_column($this->db->all("SELECT DISTINCT l.product_key FROM inventory_listings l
                WHERE l.company_id=? AND $card=?", [$company, $key]), 'product_key');
        }
        $offers = [];
        foreach ((new InventorySourceStock($this->db))->forKeys($company, $sources, true, preserveListingKeys:true) as $group) {
            $offers += $group;
        }
        $status = new InventoryMarketplaceStatus($this->db);
        $explicit = self::explicitRule($question);
        $lines = [];
        foreach ($selected ?: $channels as $label) {
            $active = array_filter($offers, static fn($row) => $row['provider'] === $label && $row['saleActive'] === true);
            if (count($active) !== 1) continue;
            $ref = array_key_first($active);
            $offer = $active[$ref];
            if ($offer['health'] !== 'current' || trim($offer['sku']) === '' || empty($offer['offerPriceCents'])) continue;
            $rule = $explicit ?? ($rules[$label] ?? null);
            if (!$rule) continue;
            $page = $status->products($company, ['provider'=>$label, 'query'=>$offer['sku'], 'pageSize'=>100], true);
            if (!$page['ready'] || $page['total'] > 100) continue;
            $matches = array_values(array_filter($page['items'], static fn($row) => $row['sku'] === $offer['sku']));
            if (count($matches) !== 1 || ($label.':'.$matches[0]['listingKey']) !== $ref || $matches[0]['priceCents'] !== $offer['offerPriceCents']) continue;
            $quote = InventoryChannelPricePreview::quote($cost, $rule);
            $lines[] = $label.' — mevcut '.self::money($offer['offerPriceCents']).', öneri '.self::money($quote['priceGrossCents']);
        }
        if (!$lines) return 'Güncel ilan ve fiyat kuralı gerekli. Stok koduyla birlikte net kargo, net gider, KDV, komisyon ve marj değerlerini belirtin.';
        return implode("\n", ["$sku için KDV dahil hesaplama. Fiyat değiştirilmedi.", ...$lines]);
    }

    private static function explicitRule(string $question): ?array
    {
        $rule = [];
        foreach (['kargo'=>'shippingNetCents', 'gider'=>'otherNetCents', 'KDV'=>'salesVatBasisPoints',
                  'komisyon'=>'effectiveCommissionBasisPoints', 'marj'=>'targetNetMarginBasisPoints'] as $word=>$field) {
            if (!preg_match('/\b'.$word.'\s*[:=]?\s*%?(\d{1,8})(?:[.,](\d{1,2}))?(?![\d.,]\d|\d)/iu', $question, $match)) return null;
            $rule[$field] = (int)$match[1]*100 + (int)str_pad($match[2] ?? '', 2, '0');
        }
        return $rule;
    }
}

<?php
declare(strict_types=1);
namespace Omnigo;

/** Pure simulation. Prices are TRY cents, rates are basis points of the selling price. */
final class SmartPriceEngine
{
    private const MAX_CENTS = 100_000_000_000;
    private const TTL = 21_600;
    private const STRATEGIES = ['equal', 'below', 'profit', 'buybox', 'clearance', 'fixed'];
    private const UNDERCUT = ['below', 'buybox', 'clearance'];

    private static function integer(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    public static function valid(array $rule): bool
    {
        if (!is_bool($rule['enabled'] ?? null)
            || !in_array($rule['strategy'] ?? null, self::STRATEGIES, true)
            || !in_array($rule['intervalMinutes'] ?? null, [30, 60, 120, 360], true)
            || !self::integer($rule['maxChanges'] ?? null, 1, 100)) return false;
        foreach (['commissionBps', 'marginBps', 'maxDropBps'] as $key) {
            if (!self::integer($rule[$key] ?? null, 0, 10_000)) return false;
        }
        foreach (['costCents', 'expenseCents', 'floorCents', 'ceilingCents', 'differenceCents'] as $key) {
            if (!self::integer($rule[$key] ?? null, 0, self::MAX_CENTS)) return false;
        }
        return $rule['costCents'] > 0 && $rule['costCents'] + $rule['expenseCents'] <= self::MAX_CENTS
            && $rule['commissionBps'] + $rule['marginBps'] < 10_000
            && $rule['ceilingCents'] > 0 && $rule['floorCents'] <= $rule['ceilingCents']
            && (!in_array($rule['strategy'], self::UNDERCUT, true) || $rule['differenceCents'] > 0);
    }

    private static function fresh(mixed $iso, int $now): bool
    {
        if (!is_string($iso) || !preg_match('/^(\d{4}-\d\d-\d\dT[0-2]\d:[0-5]\d:[0-5]\d)(?:\.\d+)?(Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $iso, $parts)) return false;
        $at = \DateTimeImmutable::createFromFormat(DATE_ATOM, $parts[1].$parts[2]);
        if (!$at || $at->format('Y-m-d\TH:i:s') !== $parts[1]) return false;
        $age = $now - $at->getTimestamp();
        return $age >= 0 && $age <= self::TTL;
    }

    private static function charge(int $price, int $bps): int
    {
        return intdiv($price * $bps + 9_999, 10_000);
    }

    private static function profit(int $price, array $rule): int
    {
        return $price - $rule['costCents'] - $rule['expenseCents'] - self::charge($price, $rule['commissionBps']);
    }

    private static function stop(string $reason, string $status = 'blocked'): array
    {
        return ['status'=>$status, 'reason'=>$reason, 'suggestedCents'=>null, 'profitCents'=>null, 'deltaProfitCents'=>null];
    }

    /**
     * The caller scopes history to a single company, channel and listing in chronological order.
     * @return array{status:string,reason:string,suggestedCents:?int,profitCents:?int,deltaProfitCents:?int}
     */
    public static function decide(array $row, array $rule, array $history, int $now): array
    {
        if (!self::valid($rule)) return self::stop('Maliyet, komisyon veya fiyat kuralı eksik ya da geçersiz.');
        if (!$rule['enabled']) return self::stop('Kural duraklatıldı.', 'hold');
        $strategy = $rule['strategy'];
        if ($strategy === 'fixed') return self::stop('Sabit fiyat kuralı.', 'hold');
        if (($row['active'] ?? null) !== true) return self::stop('İlan satışa açık değil.');
        $block = $row['blocked'] ?? null;
        if ($block !== '') return self::stop(is_string($block) ? $block : 'İlan kontrolleri tamamlanmadı.');
        $price = $row['priceCents'] ?? null;
        $offer = $row['competitorCents'] ?? null;
        if (!self::integer($price, 1, self::MAX_CENTS)) return self::stop('Satış fiyatı doğrulanamadı.');
        if (!self::integer($offer, 1, self::MAX_CENTS)) return self::stop('Karşılaştırılabilir rakip teklifi yok.');
        if (!self::fresh($row['competitorAt'] ?? null, $now)) return self::stop('Rakip fiyatı güncel değil.');
        if (max($price, $offer) > 3 * min($price, $offer)) return self::stop('Yüksek fiyat farkı. Ürün ve varyant eşleşmesini kontrol edin.');
        if ($strategy === 'buybox') {
            if (!is_bool($row['buyboxWon'] ?? null)) return self::stop('Buybox durumu doğrulanamadı.');
            if ($row['buyboxWon']) return self::stop('Buybox sizde.', 'hold');
        }

        // Compare direction with the last simulated price, never compound drops from that price.
        $previous = $opening = $price;
        $changes = 0;
        $start = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Istanbul'))->setTime(0, 0)->getTimestamp();
        $lastTime = $start;
        foreach ($history as $entry) {
            if (!in_array($entry['status'] ?? null, ['up', 'down'], true)) continue;
            if (!is_int($entry['at'] ?? null) || $entry['at'] > $now) return self::stop('Simülasyon geçmişi doğrulanamadı.');
            if ($entry['at'] < $start) continue;
            if ($entry['at'] < $lastTime || !self::integer($entry['priceCents'] ?? null, 1, self::MAX_CENTS)) {
                return self::stop('Simülasyon geçmişi doğrulanamadı.');
            }
            $lastTime = $entry['at'];
            if ($changes === 0) $opening = $entry['priceCents'];
            if (!self::integer($entry['suggestedCents'] ?? null, 1, self::MAX_CENTS)) return self::stop('Önceki öneri doğrulanamadı.');
            $previous = $entry['priceCents'] === $price ? $entry['suggestedCents'] : $price;
            ++$changes;
        }
        $target = $offer - (in_array($strategy, self::UNDERCUT, true) ? $rule['differenceCents'] : 0);
        if ($target <= 0 || $target < $rule['floorCents']) return self::stop('Hedef fiyat alt sınırın altında.');
        if ($target > $rule['ceilingCents']) return self::stop('Hedef fiyat üst sınırı aşıyor.');
        $profit = self::profit($target, $rule);
        if ($profit < self::charge($target, $rule['marginBps'])) return self::stop('Asgari kâr marjı korunamıyor.');
        if ($strategy === 'profit' && $target < max($previous, $price)) return self::stop('Kâr artırma kuralı fiyat düşürmez.', 'hold');
        if (in_array($strategy, ['buybox', 'clearance'], true) && $target > min($previous, $price)) {
            return self::stop('Seçili kural fiyat yükseltmez.', 'hold');
        }
        $anchor = max($price, $opening);
        if (($anchor - $target) * 10_000 > $anchor * $rule['maxDropBps']) return self::stop('Günlük düşüş sınırı aşılır.');
        $status = $target === $previous ? 'hold' : ($target > $previous ? 'up' : 'down');
        if ($status !== 'hold' && $changes >= $rule['maxChanges']) return self::stop('Günlük değişiklik sınırına ulaşıldı.');
        $reason = match ($status) {
            'hold' => 'Hedef fiyat değişmedi.',
            'up' => 'Simülasyonda fiyat artışı.',
            'down' => 'Simülasyonda fiyat düşüşü.',
        };
        return ['status'=>$status, 'reason'=>$reason, 'suggestedCents'=>$target, 'profitCents'=>$profit,
            'deltaProfitCents'=>$profit - self::profit($price, $rule)];
    }
}

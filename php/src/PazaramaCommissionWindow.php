<?php
declare(strict_types=1);
namespace Omnigo;

/** Reconcile signed commission movements against the official response total. */
final class PazaramaCommissionWindow
{
    private const OPTIONAL_FIELDS = ['couponDiscount','integrationAmount','merchantCargoDebt','stoppageAmount','amount'];

    public static function read(array $agreement, string $from, string $to, bool $includeComponents = false): array
    {
        $total = self::cents($agreement['totalCommission'] ?? null);
        $days = $seen = $components = [];
        $sum = 0;
        $rows = $agreement['transactionList'];
        // A full limit can represent a truncated response; preserve the last checked snapshot.
        if (count($rows) >= 10000) throw new SyncFailure(422);
        foreach ($rows as $raw) {
            if (!is_array($raw)) throw new SyncFailure(422);
            $stamp = $raw['transactionDate'] ?? null;
            if (!is_string($stamp)) throw new SyncFailure(422);
            $calendar = date_parse($stamp);
            if ($calendar['error_count'] || $calendar['warning_count']) throw new SyncFailure(422);
            $movement = FinanceMapper::pazarama($raw);
            $key = $movement['key'];
            $date = $movement['transactionDate'];
            if ($date < $from || $date > $to || isset($seen[$key])) throw new SyncFailure(422);
            $seen[$key] = true;
            $signed = self::cents($raw['commissionAmount'] ?? null);
            $sum += $signed;
            $days[$date] = ($days[$date] ?? 0) - $signed;
            if (!$includeComponents) continue;
            // Preserve API signs separately from the existing expense-positive display.
            $components[$date] ??= ['commissionAmount'=>0, 'allowanceAmount'=>0] + array_fill_keys(self::OPTIONAL_FIELDS, 0);
            $components[$date]['commissionAmount'] += $signed;
            $components[$date]['allowanceAmount'] += $movement['netCents'];
            foreach (self::OPTIONAL_FIELDS as $field) {
                // A missing or malformed movement invalidates only this field for this day.
                if ($components[$date][$field] === null) continue;
                $value = self::optionalCents($raw[$field] ?? null);
                $components[$date][$field] = $value === null ? null : $components[$date][$field] + $value;
            }
        }
        $result = ['days'=>$days, 'reconciled'=>$sum === $total];
        if ($includeComponents) $result['components'] = $components;
        return $result;
    }

    private static function cents(mixed $value): int
    {
        return self::optionalCents($value) ?? throw new SyncFailure(422);
    }

    private static function optionalCents(mixed $value): ?int
    {
        if ((!is_int($value) && !is_float($value) && !is_string($value))
            || !preg_match('/^(-?)([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', (string)$value, $parts)) {
            return null;
        }
        $cents = (int)$parts[2] * 100 + (int)str_pad($parts[3] ?? '', 2, '0');
        return $parts[1] === '-' ? -$cents : $cents;
    }
}

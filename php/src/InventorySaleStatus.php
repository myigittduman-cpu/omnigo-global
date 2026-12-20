<?php
declare(strict_types=1);
namespace Omnigo;

/** Sale eligibility is independent of stock. Unknown source states are never assumed live. */
final class InventorySaleStatus
{
    public static function fromSource(string $provider, array $row): ?bool
    {
        return match ($provider) {
            'hepsiburada' => self::hepsiburada($row),
            'n11' => self::n11($row),
            'koctas' => self::flag($row['active'] ?? null),
            // PTT can return active products even in the inactive search.
            'pttavm' => self::flag($row['aktif'] ?? null),
            // Approval and catalog matching do not prove that an offer is on sale.
            'pazarama' => ($row['productStatus'] ?? null) === 10 ? false : null,
            'idefix' => null,
            default => null,
        };
    }

    /** Only the seller's approved endpoint is eligible to supply positive sale evidence. */
    public static function pazaramaApproved(array $row): ?bool
    {
        foreach (['isActive', 'isOnSale'] as $flag) {
            if (array_key_exists($flag, $row) && self::flag($row[$flag]) !== true) return self::flag($row[$flag]);
        }
        if (isset($row['status']) || !empty($row['sellerProductDetailReason'])) return false;
        if (!is_int($row['state'] ?? null) || !is_int($row['productStatus'] ?? null)) return null;
        return $row['state'] === 0 && $row['productStatus'] === 1;
    }

    private static function flag(mixed $value): ?bool
    {
        return match ($value) { true, 1, '1', 'true' => true, false, 0, '0', 'false' => false, default => null };
    }

    private static function hepsiburada(array $row): ?bool
    {
        foreach (['isSuspended', 'isLocked', 'isFrozen'] as $field) {
            if (self::flag($row[$field] ?? null) === true) return false;
        }
        if (!empty($row['deactivationReasons'])) return false;
        return self::flag($row['isSalable'] ?? null);
    }

    private static function n11(array $row): ?bool
    {
        $status = strtolower(trim((string)($row['status'] ?? '')));
        $sale = strtolower(trim((string)($row['saleStatus'] ?? '')));
        if ($status !== '' && $status !== 'active') return false;
        if ($sale !== '') return $status === 'active' && $sale === 'on_sale';
        return null;
    }
}

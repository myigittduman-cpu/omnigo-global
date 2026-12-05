<?php
declare(strict_types=1);
namespace Omnigo;

final class PortalMaintenance
{
    private const DURATION_SECONDS = 3 * 60 * 60;
    private const OPERATOR_USERNAME = 'yigit.duman';

    public static function startedAt(): ?int
    {
        $file = dirname(__DIR__).'/storage/portal-maintenance.json';
        if (!is_file($file)) return null;
        $state = json_decode((string)file_get_contents($file), true);
        $start = $state['startedAt'] ?? null;
        return is_int($start) && $start > 0 ? $start : null;
    }

    public static function allows(array $user): bool
    {
        return ($user['role'] ?? '') === 'admin' && ($user['username'] ?? '') === self::OPERATOR_USERNAME;
    }

    public static function status(?int $start, bool $bypass = false, bool $allowLogin = false): array
    {
        return [
            'active' => $start !== null && !$bypass,
            'startedAt' => $start === null ? null : $start * 1000,
            'endsAt' => $start === null ? null : ($start + self::DURATION_SECONDS) * 1000,
            'serverNow' => (int)floor(microtime(true) * 1000),
            'allowLogin' => $start !== null && !$bypass && $allowLogin,
        ];
    }

    public static function fail(): never
    {
        Http::fail(503, 'Bakım çalışması devam ediyor.');
    }

    public static function reject(int $start): never
    {
        header('Retry-After: 30');
        Http::json(['error'=>'Bakım çalışması devam ediyor.', 'maintenance'=>self::status($start)], 503);
    }
}

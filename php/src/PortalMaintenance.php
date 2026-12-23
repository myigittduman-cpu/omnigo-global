<?php
declare(strict_types=1);
namespace Omnigo;

final class PortalMaintenance
{
    private const DURATION_SECONDS = 8 * 60 * 60;
    private const CUSTOMER_START = 1798025610;
    private const CUSTOMER_END = self::CUSTOMER_START + 14 * 60 * 60;
    private const OPERATOR_USERNAME = 'yigit.duman';

    public static function startedAt(): ?int
    {
        $file = dirname(__DIR__).'/storage/portal-maintenance.json';
        if (!is_file($file)) return null;
        $contents = file_get_contents($file);
        if ($contents === false) throw new \RuntimeException('Maintenance state unavailable.');
        $state = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        return self::activeStart($state['startedAt'] ?? null, time());
    }

    public static function activeStart(mixed $start, int $now): ?int
    {
        if (!is_int($start) || $start <= 0 || $start > $now) return null;
        return $now - $start < self::DURATION_SECONDS ? $start : null;
    }

    // A customer UI window must not block server jobs, login callbacks or saves in flight.
    public static function customerWindow(?string $portal, int $now): ?int
    {
        if ($portal !== 'client') return null;
        return $now >= self::CUSTOMER_START && $now < self::CUSTOMER_END ? self::CUSTOMER_START : null;
    }

    public static function customerStatus(int $start): array
    {
        return ['endsAt' => self::CUSTOMER_END * 1000, 'customerScreen' => true] + self::status($start);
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

    public static function announcement(int $start): array
    {
        $end = (new \DateTimeImmutable('@'.($start + self::DURATION_SECONDS)))
            ->setTimezone(new \DateTimeZone('Europe/Istanbul'));
        $hours = intdiv(self::DURATION_SECONDS, 3600);
        return [
            'nonce' => 'omnigo-maintenance-'.$start,
            'text' => "Omnigo’da {$hours} saatlik planlı bakım başladı. Portalların ".$end->format('d.m.Y H:i')." (TSİ) itibarıyla yeniden açılması planlanıyor.",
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

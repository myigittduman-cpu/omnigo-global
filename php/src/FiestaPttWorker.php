<?php
declare(strict_types=1);
namespace Omnigo;

final class FiestaPttWorker
{
    public static function allowed(array $server, array $policy): bool
    {
        $token = $server['HTTP_X_OMNIGO_FIESTA_PTT'] ?? '';
        $ip = $server['REMOTE_ADDR'] ?? '';
        return ($server['HTTPS'] ?? '') === 'on'
            && is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false
            && $ip === ($policy['address'] ?? null)
            && is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) === 1
            && is_string($policy['digest'] ?? null)
            && hash_equals($policy['digest'], hash('sha256', $token));
    }

    public static function handle(Database $db): never
    {
        $path = dirname(__DIR__).'/storage/fiesta-ptt-worker.json';
        try {
            $raw = is_file($path) ? file_get_contents($path, false, null, 0, 1025) : false;
            $policy = is_string($raw) && strlen($raw)<=1024 ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            $policy = null;
        }
        if (!is_array($policy) || !self::allowed($_SERVER, $policy)) Http::fail(403, 'Erişim reddedildi.');
        $input = Http::body(24000);
        $worker = new FiestaPttIngest($db, new IntegrationVault($db, dirname(__DIR__).'/storage/backup.key'));
        Http::json($input === ['mode'=>'config'] ? $worker->config() : $worker->receive($input));
    }
}

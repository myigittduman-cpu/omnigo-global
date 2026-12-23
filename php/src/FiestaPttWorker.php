<?php
declare(strict_types=1);
namespace Omnigo;

final class FiestaPttWorker
{
    public static function allowed(array $server, array $policy): bool
    {
        return self::scope($server, $policy) !== null;
    }

    /** @return array{store:string,companyId:int,connection:string}|null */
    public static function scope(array $server, array $policy): ?array
    {
        $token = $server['HTTP_X_OMNIGO_FIESTA_PTT'] ?? '';
        $ip = $server['REMOTE_ADDR'] ?? '';
        if (($server['HTTPS'] ?? '') !== 'on' || !is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)
            || !is_string($token) || !preg_match('/^[0-9a-f]{64}$/D', $token)) return null;

        $received = hash('sha256', $token);
        $match = null;
        foreach (self::validatedStores($policy) as $store => $entry) {
            if (hash_equals($entry['digest'], $received) && $entry['address'] === $ip) {
                $match = ['store'=>$store, 'companyId'=>$entry['companyId'], 'connection'=>$entry['connection']];
            }
        }
        return $match;
    }

    public static function scheduledStore(int $company, string $connection, ?array $policy = null): ?string
    {
        foreach (self::validatedStores($policy ?? self::readPolicy()) as $store => $entry) {
            if ($entry['companyId'] === $company && $entry['connection'] === $connection) return $store;
        }
        return null;
    }

    private static function validatedStores(array $policy): array
    {
        if (count($policy) !== 1 || !is_array($policy['stores'] ?? null)) return [];
        $digests = $companies = $connections = [];
        foreach ($policy['stores'] as $store => $entry) {
            if (!is_string($store) || !FiestaPttIngest::supports($store) || !is_array($entry)
                || count($entry) !== 4 || !is_string($entry['digest'] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $entry['digest'])
                || !is_string($entry['address'] ?? null) || !filter_var($entry['address'], FILTER_VALIDATE_IP)
                || !is_int($entry['companyId'] ?? null) || $entry['companyId'] < 1
                || !is_string($entry['connection'] ?? null)
                || !preg_match('/^([1-9][0-9]{0,18}):[1-9][0-9]{0,18}$/D', $entry['connection'], $parts)
            ) return [];
            $record = $parts[1];
            if (isset($digests[$entry['digest']]) || isset($companies[$entry['companyId']])
                || isset($connections[$record])) return [];
            $digests[$entry['digest']] = $companies[$entry['companyId']] = $connections[$record] = true;
        }
        return $policy['stores'];
    }

    private static function readPolicy(): array
    {
        $path = dirname(__DIR__).'/storage/fiesta-ptt-worker.json';
        try {
            $raw = is_file($path) ? file_get_contents($path, false, null, 0, 4097) : false;
            $policy = is_string($raw) && strlen($raw)<=4096 ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            $policy = null;
        }
        return is_array($policy) ? $policy : [];
    }

    public static function handle(Database $db): never
    {
        $scope = self::scope($_SERVER, self::readPolicy());
        if ($scope === null) Http::fail(403, 'Erişim reddedildi.');
        $input = Http::body(24000);
        $worker = new FiestaPttIngest($db, new IntegrationVault($db, dirname(__DIR__).'/storage/backup.key'), $scope);
        Http::json(self::dispatch($worker, $input));
    }

    public static function dispatch(FiestaPttIngest $worker, array $input): array
    {
        if (!array_key_exists('mode', $input)) return $worker->receive($input);
        if ($input === ['mode'=>'config']) return $worker->config();
        if ($input['mode'] === 'receipt') return $worker->receipt($input);
        Http::fail(400, 'Hakediş isteği geçersiz.');
    }
}

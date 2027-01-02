<?php
declare(strict_types=1);
namespace Omnigo;

/** Scoped receipt endpoint for the two authenticated Vizyona seller panels. */
final class VizyonaPayoutWorker
{
    private const PROVIDERS = ['n11','koctas'];

    public static function scope(array $server, array $policy): ?string
    {
        $token = $server['HTTP_X_OMNIGO_VIZYONA_PAYOUT'] ?? null;
        $address = $server['REMOTE_ADDR'] ?? null;
        if (($server['HTTPS'] ?? null) !== 'on' || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)
            || !is_string($address) || !filter_var($address,FILTER_VALIDATE_IP)) return null;
        $digest = hash('sha256',$token);
        $matches = [];
        foreach (self::PROVIDERS as $provider) {
            $entry = $policy[$provider] ?? [];
            if (is_string($entry['digest'] ?? null) && ($entry['address'] ?? null) === $address
                && hash_equals($entry['digest'],$digest)) $matches[] = $provider;
        }
        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function handle(Database $db): never
    {
        if (($_SERVER['REQUEST_METHOD'] ?? null) !== 'POST') Http::fail(405,'İstek yöntemi geçersiz.');
        $file = dirname(__DIR__).'/storage/vizyona-payout-worker.json';
        if (!is_file($file) || is_link($file)) Http::fail(403,'Erişim reddedildi.');
        $raw = file_get_contents($file,false,null,0,4097);
        if (!is_string($raw) || strlen($raw) > 4096) Http::fail(403,'Erişim reddedildi.');
        $policy = json_decode($raw,true,5);
        $provider = self::scope($_SERVER,is_array($policy) ? $policy : []);
        if ($provider === null) Http::fail(403,'Erişim reddedildi.');
        if (!PazaramaCommissionStore::available($db)) Http::fail(503,'Hakediş aktarımı kullanılamıyor.');
        $vault = new IntegrationVault($db,dirname(__DIR__).'/storage/backup.key');
        Http::json(self::dispatch($db,$vault,$provider,Http::body(24000)));
    }

    public static function dispatch(Database $db, IntegrationVault $vault, string $provider, array $input): array
    {
        $company = (new UpcomingPayoutStore($db))->pilot();
        if ($company === null || !in_array($provider,self::PROVIDERS,true)) Http::fail(403,'Mağaza doğrulanamadı.');
        $source = new UpcomingPayoutSource($db,$vault);
        $expected = $source->configured($company)[$provider] ?? null;
        if ($expected === null) Http::fail(403,'Pazaryeri bağlantısı doğrulanamadı.');
        if ($input === ['mode'=>'config']) return ['provider'=>$provider,...$expected];
        if (count($input) !== 4 || ($input['identity'] ?? null) !== $expected['identity']
            || ($input['connection'] ?? null) !== $expected['connection']
            || !is_array($input['rows'] ?? null) || !is_int($input['observedAt'] ?? null)) {
            Http::fail(400,'Hakediş bildirimi geçersiz.');
        }
        return $source->receive($company,$provider,$expected['identity'],$expected['connection'],$input['rows'],$input['observedAt']);
    }
}

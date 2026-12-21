<?php
declare(strict_types=1);
namespace Omnigo;

/** Record issuance inside the credential transaction. Never infer an age from login time. */
final class PasswordAge
{
    private const MAX_SECONDS = 365 * 86400;
    private const KEY = 'portal-password-issued-at-v1';

    public static function record(Database $db, int $id, string $hash): void
    {
        // Legacy installations can still bootstrap before account settings are installed.
        if (!IntegrationImportSchema::tableAvailable($db, 'user_preferences', 'profile_key')) return;
        $key = hash('sha256', self::KEY);
        $issued = time();
        $payload = json_encode([
            'tag'=>hash('sha256', $id.'|'.$issued.'|'.$hash)
        ], JSON_THROW_ON_ERROR);
        $db->run('DELETE FROM user_preferences WHERE user_id=? AND profile_key=?', [$id,$key]);
        $db->run('INSERT INTO user_preferences(user_id,profile_key,payload,version,updated) VALUES(?,?,?,1,?)',
            [$id,$key,$payload,$issued]);
    }

    public static function enforce(Database $db, array $config, array $user): void
    {
        if (self::due($db,$config,$user)) self::rejectExpired();
    }

    public static function rejectExpired(): never
    {
        Http::fail(401,'Giriş ekranındaki “Şifremi unuttum” bağlantısıyla şifrenizi yenileyin.');
    }

    public static function due(Database $db, array $config, array $user): bool
    {
        if (!empty($config['store_review']) ||
            ($config['require_password_expiry'] ?? (getenv('OMNIGO_REQUIRE_PASSWORD_EXPIRY') === '1')) !== true) return false;
        $row = $db->one('SELECT payload,updated FROM user_preferences WHERE user_id=? AND profile_key=?',
            [$user['id'],hash('sha256', self::KEY)]);
        return self::status($user, $row ?? [], time()) !== 'current';
    }

    public static function status(array $user, array $row, int $now): string
    {
        $issued = (int)($row['updated'] ?? 0);
        if ($issued <= 0 || $issued > $now) return 'unknownAge';
        $data = json_decode((string)($row['payload'] ?? ''), true, 8);
        $expected = hash('sha256', $user['id'].'|'.$issued.'|'.$user['password']);
        if (!is_string($data['tag'] ?? null) || !hash_equals($expected,$data['tag'])) return 'unknownAge';
        return $issued <= $now - self::MAX_SECONDS ? 'expired' : 'current';
    }
}

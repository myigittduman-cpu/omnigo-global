<?php
declare(strict_types=1);
namespace Omnigo;

/** Read one verified binary key per configured storage path. */
final class StorageKey
{
    private const PIN = 'OMNIGO_STORAGE_KEY_SHA256';

    public static function managed(): bool
    {
        return self::remote() || getenv(self::PIN, true) !== false;
    }

    public static function remote(): bool
    {
        return getenv('OMNIGO_STORAGE_PROVIDER',true) !== false;
    }

    public static function available(string $path): bool
    {
        $target=self::remote() ? $path.'.kms' : $path;
        return is_file($target) && is_readable($target);
    }

    private static function fromKms(string $path,string $pin): string
    {
        static $cache=null;
        if (getenv('OMNIGO_STORAGE_PROVIDER',true)!=='aws-kms' || !preg_match('/^[a-f0-9]{64}$/D',$pin))
            throw new \RuntimeException('Depolama anahtarı sağlayıcısı eksik veya geçersiz.');
        $source=[$path,$pin,getenv('OMNIGO_KMS_KEY_ARN',true)];
        if ($cache && $cache['source']===$source && $cache['until']>hrtime(true)) return $cache['key'];
        $cache=null;
        try {
            $key=AwsStorageKey::configured()->read($path.'.kms',$pin);
            $cache=['source'=>$source,'until'=>hrtime(true)+60_000_000_000,'key'=>$key];
            return $key;
        } catch (\Throwable) {
            throw new \RuntimeException('Depolama anahtarı KMS üzerinden doğrulanamadı.');
        }
    }

    public static function read(string $path): string
    {
        $pin = getenv(self::PIN, true);
        if (self::remote()) return self::fromKms($path,(string)$pin);
        try {
            $key = is_file($path) ? @file_get_contents($path, false, null, 0, 33) : false;
        } catch (\Throwable) {
            $key = false;
        }
        if (!is_string($key) || strlen($key) !== 32) {
            throw new \RuntimeException('Depolama anahtarı hazır değil.');
        }
        if ($pin !== false && !hash_equals(hash('sha256', $key), $pin)) {
            throw new \RuntimeException('Depolama anahtarı doğrulanamadı.');
        }
        return $key;
    }
}

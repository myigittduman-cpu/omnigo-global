<?php
declare(strict_types=1);
namespace Omnigo;

/** The secret provider projects a binary key at the existing storage path. */
final class StorageKey
{
    private const PIN = 'OMNIGO_STORAGE_KEY_SHA256';

    public static function managed(): bool
    {
        return getenv(self::PIN, true) !== false;
    }

    public static function read(string $path): string
    {
        $pin = getenv(self::PIN, true);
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

<?php
declare(strict_types=1);
namespace Omnigo;

final class PortalConfiguration
{
    public static function load(string $path): array
    {
        try {
            $config = self::read($path);
            $mailPath = dirname($path).'/mail.config.php';
            if (is_file($mailPath)) {
                $config['mail'] = self::read($mailPath);
            }
            return $config;
        } catch (\Throwable) {
            throw new \RuntimeException('Portal configuration unavailable.');
        }
    }

    private static function read(string $path): array
    {
        if (!is_readable($path)) throw new \RuntimeException();
        return require $path;
    }
}

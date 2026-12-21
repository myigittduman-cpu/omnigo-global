<?php
declare(strict_types=1);
namespace Omnigo;

final class TablePageSize
{
    public static function resolve(mixed $value, int $default): int
    {
        if (!is_int($value) && !is_string($value)) return $default;
        return in_array((string)$value, ['20', '50', '100'], true) ? (int)$value : $default;
    }
}

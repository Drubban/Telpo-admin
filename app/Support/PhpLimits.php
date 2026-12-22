<?php

namespace App\Support;

/** Limites de subida de archivos de PHP (php.ini), para avisar antes de que una subida falle en silencio. */
final class PhpLimits
{
    /** "200M" -> bytes. 0 o -1 = sin limite. */
    public static function bytes(string|false $value): int
    {
        if ($value === false || trim($value) === '' || (int) $value <= 0 && ! preg_match('/[kmg]/i', (string) $value)) {
            return PHP_INT_MAX;
        }
        $number = (float) $value;
        $unit = strtolower(substr(trim($value), -1));

        return (int) match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** Tamano maximo real de una subida: el menor entre upload_max_filesize y post_max_size. */
    public static function uploadBytes(): int
    {
        return min(self::bytes(ini_get('upload_max_filesize')), self::bytes(ini_get('post_max_size')));
    }
}

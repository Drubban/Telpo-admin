<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Device;

/**
 * Volumen del aviso de tope (solo ese sonido; no toca el volumen general de la Telpo).
 * Valor general en la web + ajuste opcional por unidad. null = sin ajuste (el aviso suena como antes).
 */
final class BumpVolume
{
    public const KEY = 'bump_volume';

    public const MIN = 10;

    public const MAX = 100;

    public static function normalize(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        return max(self::MIN, min(self::MAX, (int) round((float) $value)));
    }

    public static function global(): ?int
    {
        try {
            return self::normalize(AppSetting::read(self::KEY));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public static function setGlobal(?int $value): void
    {
        AppSetting::write(self::KEY, $value === null ? null : (string) $value);
    }

    /** Valor que recibe la Telpo: el de la unidad si lo tiene, si no el general. */
    public static function effective(Device $device): ?int
    {
        $own = self::normalize($device->getAttribute('bump_volume'));

        return $own ?? self::global();
    }

    /** @return array{bump_volume: ?int} ajustes que viajan en el pulso y en la sincronizacion */
    public static function payload(Device $device): array
    {
        try {
            return ['bump_volume' => self::effective($device)];
        } catch (\Throwable $e) {
            report($e);

            return ['bump_volume' => null];
        }
    }
}

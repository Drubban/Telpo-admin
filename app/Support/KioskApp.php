<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Device;

/**
 * Version objetivo del kiosko (esta misma app launcher). Si el administrador no fija una a mano,
 * la objetivo es la mas alta que reporta cualquier equipo: "desactualizada" significa "hay otra
 * mas nueva en la flota". Un equipo que aun no reporta el codigo de version tiene una app anterior.
 */
final class KioskApp
{
    public const KEY_CODE = 'kiosk_target_code';

    public const KEY_NAME = 'kiosk_target_name';

    public static function package(): string
    {
        return (string) config('telpo.kiosk_app_package');
    }

    /** @return array{code: ?int, name: ?string, source: 'manual'|'auto'|'none'} */
    public static function target(): array
    {
        $manual = AppSetting::read(self::KEY_CODE);
        if ($manual !== null && ctype_digit($manual)) {
            return ['code' => (int) $manual, 'name' => AppSetting::read(self::KEY_NAME), 'source' => 'manual'];
        }

        $best = Device::query()
            ->whereNotNull('app_version_code')
            ->orderByDesc('app_version_code')
            ->first(['app_version', 'app_version_code']);

        return $best
            ? ['code' => (int) $best->app_version_code, 'name' => $best->app_version, 'source' => 'auto']
            : ['code' => null, 'name' => null, 'source' => 'none'];
    }

    /** current | outdated | unknown para un equipo. */
    public static function stateOf(Device $device, ?int $targetCode): string
    {
        if ($device->last_seen_at === null) {
            return 'unknown';
        }
        if ($targetCode === null) {
            return $device->app_version_code !== null ? 'current' : 'unknown';
        }

        return ($device->app_version_code !== null && $device->app_version_code >= $targetCode) ? 'current' : 'outdated';
    }
}

<?php

namespace App\Support;

/**
 * Lista cerrada de ordenes remotas. La web solo manda el nombre de la accion; los comandos de adb
 * son constantes de este archivo, asi que nada escrito en la web llega a una terminal.
 * Los comandos usan comillas simples (las dobles se alteran al pasar por Windows).
 */
final class RemoteActions
{
    /** danger: none | warn (confirmar) | high (confirmar fuerte) */
    public const ACTIONS = [
        'status' => ['label' => 'Ver estado', 'danger' => 'none'],
        'reboot' => ['label' => 'Reiniciar Telpo', 'danger' => 'warn'],
        'poweroff' => ['label' => 'Apagar Telpo', 'danger' => 'high'],
        'airplane_cycle' => ['label' => 'Reiniciar red (modo avión 5 s)', 'danger' => 'warn'],
        'airplane_off' => ['label' => 'Quitar modo avión', 'danger' => 'none'],
        'wifi_on' => ['label' => 'Encender Wi-Fi', 'danger' => 'none'],
        'wifi_off' => ['label' => 'Apagar Wi-Fi', 'danger' => 'high'],
        'data_on' => ['label' => 'Encender datos móviles', 'danger' => 'none'],
        'data_off' => ['label' => 'Apagar datos móviles', 'danger' => 'high'],
        'open_kiosk' => ['label' => 'Abrir el kiosko', 'danger' => 'none'],
        'restart_app' => ['label' => 'Reiniciar el kiosko', 'danger' => 'warn'],
        'screen_wake' => ['label' => 'Encender pantalla', 'danger' => 'none'],
        'screen_sleep' => ['label' => 'Apagar pantalla', 'danger' => 'none'],
    ];

    public static function keys(): array
    {
        return array_keys(self::ACTIONS);
    }

    public static function exists(string $action): bool
    {
        return isset(self::ACTIONS[$action]);
    }

    /** Un solo llamado a adb que junta todo el estado (una linea clave=valor por dato). */
    public static function statusScript(string $package): string
    {
        return implode('; ', [
            'echo airplane=$(settings get global airplane_mode_on)',
            'echo mobile_data=$(settings get global mobile_data)',
            'echo wifi=$(settings get global wifi_on)',
            'echo uptime=$(cat /proc/uptime)',
            'echo battery_level=$(dumpsys battery | grep -m1 level)',
            'echo battery_status=$(dumpsys battery | grep -m1 status)',
            'echo battery_powered=$(dumpsys battery | grep -m1 powered)',
            'echo storage=$(df /data | tail -n 1)',
            'echo version=$(dumpsys package '.$package.' | grep -m1 versionName)',
            'echo sdk=$(getprop ro.build.version.release)',
        ]);
    }

    /** Convierte la salida del script de estado en datos legibles. */
    public static function parseStatus(string $out): array
    {
        $kv = [];
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (preg_match('/^([a-z_]+)=(.*)$/', trim($line), $m)) {
                $kv[$m[1]] = trim($m[2]);
            }
        }

        $num = fn (string $key) => isset($kv[$key]) && preg_match('/(-?\d+)\s*$/', $kv[$key], $m) ? (int) $m[1] : null;
        $flag = fn (?string $v) => $v === null || $v === '' || $v === 'null' ? null : $v === '1';

        $uptimeS = isset($kv['uptime']) ? (int) floor((float) strtok($kv['uptime'], ' ')) : null;

        $storage = null;
        if (isset($kv['storage']) && preg_match('/^\S+\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)%/', $kv['storage'], $m)) {
            // df en Android: Size Used Avail Use% en bloques de 1 KB.
            $storage = ['total_mb' => intdiv((int) $m[1], 1024), 'free_mb' => intdiv((int) $m[3], 1024), 'used_percent' => (int) $m[4]];
        }

        return [
            'airplane_mode' => $flag($kv['airplane'] ?? null),
            'mobile_data' => $flag($kv['mobile_data'] ?? null),
            'wifi' => $flag($kv['wifi'] ?? null),
            'uptime_s' => $uptimeS,
            'battery_percent' => $num('battery_level'),
            'battery_charging' => isset($kv['battery_powered']) ? str_contains($kv['battery_powered'], 'true') : null,
            'storage' => $storage,
            'app_version' => isset($kv['version']) ? trim(preg_replace('/^versionName=/', '', $kv['version'])) : null,
            'android' => $kv['sdk'] ?? null,
        ];
    }
}

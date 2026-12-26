<?php

namespace App\Support;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Llamadas a adb desde el servidor. Los argumentos viajan como arreglo (nunca como texto de shell),
 * asi que nada de lo que venga de la web puede inyectar comandos.
 */
final class Adb
{
    /** Rango 100.64.0.0/10 que Tailscale asigna a los equipos. Solo estas IP se aceptan como destino. */
    public static function isTailscaleIp(?string $ip): bool
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $long = ip2long($ip);

        return $long !== false && ($long & 0xFFC00000) === 0x64400000;
    }

    public static function binary(): string
    {
        return (string) config('telpo.adb.path', 'adb');
    }

    public static function port(): int
    {
        return (int) config('telpo.adb.port', 5555);
    }

    /** "IP:puerto" como lo usa adb para identificar el equipo. */
    public static function serial(string $ip): string
    {
        return $ip.':'.self::port();
    }

    /**
     * Ejecuta adb con los argumentos dados.
     *
     * @param  list<string>  $args
     * @return array{0: int, 1: string} codigo de salida y salida combinada (124 = tiempo agotado, 127 = no se pudo ejecutar)
     */
    public static function run(array $args, int $timeoutSeconds): array
    {
        try {
            $process = new Process(array_merge([self::binary()], $args));
            $process->setTimeout($timeoutSeconds);
            $process->run();

            return [$process->getExitCode() ?? -1, trim($process->getOutput()."\n".$process->getErrorOutput())];
        } catch (ProcessTimedOutException) {
            return [124, "Tiempo agotado ({$timeoutSeconds} s)."];
        } catch (\Throwable $e) {
            return [127, 'No se pudo ejecutar adb: '.$e->getMessage()];
        }
    }

    /**
     * Conecta con el equipo con reintentos. Por Tailscale el primer paquete puede tardar (el camino
     * directo aun no se abre o la Telpo estaba dormida) y adb se rinde antes; el segundo intento casi
     * siempre entra. Antes de cada intento se suelta cualquier conexion vieja que adb tenga de esa IP.
     *
     * @return array{0: bool, 1: string} conectado y ultimo mensaje de adb
     */
    public static function connect(string $serial): array
    {
        $attempts = max(1, (int) config('telpo.adb.connect_attempts', 2));
        $timeout = (int) config('telpo.adb.connect_timeout', 25);
        $out = '';

        for ($i = 1; $i <= $attempts; $i++) {
            self::run(['disconnect', $serial], 8);
            [, $out] = self::run(['connect', $serial], $timeout);
            if (preg_match('/(connected to|already connected)/i', $out)) {
                return [true, $out];
            }
            if ($i < $attempts) {
                sleep(3);
            }
        }

        return [false, $out];
    }

    /** Version de adb si se puede ejecutar; null si no (ruta mal configurada o no instalado). */
    public static function version(): ?string
    {
        [$code, $out] = self::run(['version'], 8);
        if ($code !== 0 || ! preg_match('/Android Debug Bridge version [^\r\n]+/i', $out, $m)) {
            return null;
        }

        return $m[0];
    }
}

<?php

namespace App\Support;

/**
 * Lanza procesos independientes (php artisan telpo:run-updates) que instalan las actualizaciones en
 * segundo plano. La peticion web responde de inmediato: una instalacion por Tailscale puede tardar
 * minutos y el servidor de desarrollo atiende de a una peticion, asi que no se espera aqui.
 */
final class UpdateWorkers
{
    public static function spawn(int $updateId, int $count): bool
    {
        $count = max(1, min($count, (int) config('telpo.adb.workers', 3)));
        $ok = true;
        for ($i = 0; $i < $count; $i++) {
            $ok = self::launch($updateId) && $ok;
        }

        return $ok;
    }

    private static function launch(int $updateId): bool
    {
        $php = self::phpBinary();
        $artisan = base_path('artisan');
        $log = storage_path('logs/update-workers.log');

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                // "start /B" devuelve al instante y el proceso sigue vivo cuando termina la peticion.
                $command = sprintf('start "" /B "%s" "%s" telpo:run-updates %d >> "%s" 2>&1', $php, $artisan, $updateId, $log);
                $handle = popen($command, 'r');
            } else {
                $command = sprintf(
                    'nohup %s %s telpo:run-updates %d >> %s 2>&1 &',
                    escapeshellarg($php), escapeshellarg($artisan), $updateId, escapeshellarg($log)
                );
                $handle = popen($command, 'r');
            }
            if ($handle === false) {
                return false;
            }
            pclose($handle);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Ejecutable de PHP de linea de comandos (con php-fpm, PHP_BINARY apunta a fpm y no sirve). */
    private static function phpBinary(): string
    {
        $binary = PHP_BINARY;
        if ($binary === '' || preg_match('/(fpm|cgi)/i', basename($binary))) {
            $binary = PHP_BINDIR.DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        }

        return $binary;
    }
}

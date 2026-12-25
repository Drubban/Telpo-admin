<?php

namespace App\Support;

/**
 * Lanza procesos independientes de artisan en segundo plano: instalaciones (telpo:run-updates),
 * y ordenes remotas (telpo:run-commands). Las programaciones las suelta el programador de tareas.
 * La peticion web responde de inmediato: una orden por Tailscale puede tardar minutos y el servidor
 * de desarrollo atiende de a una peticion, asi que no se espera aqui.
 */
final class UpdateWorkers
{
    public static function spawn(int $updateId, int $count): bool
    {
        $count = max(1, min($count, (int) config('telpo.adb.workers', 3)));
        $ok = true;
        for ($i = 0; $i < $count; $i++) {
            $ok = self::launch('telpo:run-updates '.$updateId, 'update-workers.log') && $ok;
        }

        return $ok;
    }

    /** Un trabajador de ordenes remotas (toma las pendientes de todas las unidades). */
    public static function spawnCommands(int $count = 1): bool
    {
        $ok = true;
        for ($i = 0; $i < max(1, min($count, 3)); $i++) {
            $ok = self::launch('telpo:run-commands', 'command-workers.log') && $ok;
        }

        return $ok;
    }

    /** @param  string  $artisanArgs  solo comandos y numeros fijos del codigo, nunca texto de la web */
    private static function launch(string $artisanArgs, string $logName): bool
    {
        $php = self::phpBinary();
        $artisan = base_path('artisan');
        $log = storage_path('logs/'.$logName);

        try {
            if (PHP_OS_FAMILY === 'Windows') {
                // Un hijo creado con popen hereda los sockets del servidor web (el puerto 8000 quedaria
                // ocupado aunque el servidor se cierre). Por eso se lanza con Start-Process, que usa
                // ShellExecute y no hereda nada; PowerShell termina en cuanto lo lanza.
                $inner = sprintf('/c ""%s" "%s" %s >> "%s" 2>&1"', $php, $artisan, $artisanArgs, $log);
                $script = sprintf(
                    "Start-Process -WindowStyle Hidden -FilePath 'cmd.exe' -ArgumentList '%s'",
                    str_replace("'", "''", $inner)
                );
                $command = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand '
                    .base64_encode(mb_convert_encoding($script, 'UTF-16LE', 'UTF-8'));
            } else {
                $command = sprintf(
                    'nohup %s %s %s >> %s 2>&1 &',
                    escapeshellarg($php), escapeshellarg($artisan), $artisanArgs, escapeshellarg($log)
                );
            }
            $handle = popen($command, 'r');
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

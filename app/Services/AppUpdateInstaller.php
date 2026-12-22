<?php

namespace App\Services;

use App\Models\AppUpdateRun;
use App\Support\Adb;

/**
 * Instala un APK en un equipo por adb sobre Tailscale. Equivale a lo que se hacia a mano:
 *   adb connect IP:5555
 *   adb -s IP:5555 install -r app-release.apk
 *   adb -s IP:5555 shell am start -n com.empresa.telpo/.MainActivity
 * y al final lee la version instalada para confirmar que el cambio se hizo.
 */
class AppUpdateInstaller
{
    public function run(AppUpdateRun $run): void
    {
        $update = $run->appUpdate;
        $ip = $run->ip;

        if (! Adb::isTailscaleIp($ip)) {
            $this->finish($run, AppUpdateRun::FAILED, 'La IP no está en el rango de Tailscale (100.64.0.0/10).');

            return;
        }
        if ($update === null || ! is_file($update->absolutePath())) {
            $this->finish($run, AppUpdateRun::FAILED, 'El APK ya no está en el servidor. Vuelve a subirlo.');

            return;
        }

        $serial = Adb::serial($ip);
        $connectTimeout = (int) config('telpo.adb.connect_timeout', 25);

        // 1. Conexion.
        [, $out] = Adb::run(['connect', $serial], $connectTimeout);
        if (! preg_match('/(connected to|already connected)/i', $out)) {
            $this->finish($run, AppUpdateRun::UNREACHABLE, 'No respondió en '.$serial.': '.$this->firstLine($out));

            return;
        }

        // 2. Estado: "unauthorized" = el equipo no conoce la llave adb de este servidor.
        [, $state] = Adb::run(['-s', $serial, 'get-state'], 15);
        if (str_contains($state, 'unauthorized')) {
            $this->finish($run, AppUpdateRun::UNAUTHORIZED, 'El equipo no autoriza a este servidor (copia las llaves adbkey del PC donde ya funciona adb).');
            Adb::run(['disconnect', $serial], 10);

            return;
        }
        if (trim($state) !== 'device') {
            $this->finish($run, AppUpdateRun::UNREACHABLE, 'El equipo no está listo para adb ('.$this->firstLine($state).').');
            Adb::run(['disconnect', $serial], 10);

            return;
        }

        // 3. Instalacion (-r reemplaza la version instalada y conserva sus datos).
        [, $install] = Adb::run(
            ['-s', $serial, 'install', '-r', $update->absolutePath()],
            (int) config('telpo.adb.install_timeout', 420)
        );
        if (! preg_match('/\bSuccess\b/', $install)) {
            $this->finish($run, AppUpdateRun::FAILED, $this->installError($install));
            Adb::run(['disconnect', $serial], 10);

            return;
        }

        // 4. Abrir el kiosko de nuevo.
        Adb::run(['-s', $serial, 'shell', 'am', 'start', '-n', (string) config('telpo.adb.activity')], 20);

        // 5. Confirmar la version que quedo instalada.
        [, $dump] = Adb::run(['-s', $serial, 'shell', 'dumpsys', 'package', (string) config('telpo.kiosk_app_package')], 25);
        $name = preg_match('/versionName=([^\s]+)/', $dump, $m) ? substr($m[1], 0, 40) : null;
        $code = preg_match('/versionCode=(\d+)/', $dump, $m) ? (int) $m[1] : null;
        $run->installed_version_name = $name;
        $run->installed_version_code = $code;

        Adb::run(['disconnect', $serial], 10);

        // Si se indicó el código esperado y no coincide, algo no quedó como se esperaba.
        if ($update->version_code !== null && $code !== null && $code !== (int) $update->version_code) {
            $this->finish($run, AppUpdateRun::FAILED, "Quedó la versión {$name} (código {$code}) y se esperaba el código {$update->version_code}.");

            return;
        }

        $this->finish($run, AppUpdateRun::SUCCESS, $name !== null ? "Instalada {$name}".($code !== null ? " (código {$code})" : '') : 'Instalada.');
    }

    private function finish(AppUpdateRun $run, string $status, string $message): void
    {
        $run->status = $status;
        $run->message = mb_substr($message, 0, 480);
        $run->finished_at = now();
        $run->save();
    }

    private function firstLine(string $text): string
    {
        $line = trim(strtok(trim($text), "\n") ?: '');

        return $line === '' ? 'sin respuesta' : mb_substr($line, 0, 160);
    }

    /** Motivo legible a partir de la salida de "adb install". */
    private function installError(string $output): string
    {
        if (preg_match('/Failure \[([A-Z_]+)/', $output, $m)) {
            return match ($m[1]) {
                'INSTALL_FAILED_UPDATE_INCOMPATIBLE', 'INSTALL_FAILED_SHARED_USER_INCOMPATIBLE' => 'La firma del APK es distinta a la de la app instalada: hay que desinstalar antes en ese equipo (se pierden sus datos locales).',
                'INSTALL_FAILED_VERSION_DOWNGRADE' => 'El APK es de una versión menor a la instalada.',
                'INSTALL_FAILED_INSUFFICIENT_STORAGE' => 'El equipo no tiene espacio suficiente.',
                'INSTALL_FAILED_OLDER_SDK' => 'El APK requiere una versión de Android más nueva.',
                'INSTALL_FAILED_USER_RESTRICTED' => 'Una restricción del equipo impide instalar apps.',
                default => 'Falló la instalación: '.$m[1],
            };
        }

        return 'Falló la instalación: '.$this->firstLine($output);
    }
}

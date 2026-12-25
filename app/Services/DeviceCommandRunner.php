<?php

namespace App\Services;

use App\Models\DeviceCommand;
use App\Support\Adb;
use App\Support\RemoteActions;

/**
 * Ejecuta una orden remota en una Telpo por adb sobre Tailscale: conecta, comprueba que el equipo
 * autoriza al servidor, corre la accion y desconecta.
 */
class DeviceCommandRunner
{
    public function run(DeviceCommand $command): void
    {
        $ip = $command->ip;
        if (! RemoteActions::exists($command->action)) {
            $this->finish($command, DeviceCommand::FAILED, 'Acción no permitida.');

            return;
        }
        if (! Adb::isTailscaleIp($ip)) {
            $this->finish($command, DeviceCommand::FAILED, 'La IP no está en el rango de Tailscale (100.64.0.0/10).');

            return;
        }

        $serial = Adb::serial($ip);

        [, $out] = Adb::run(['connect', $serial], (int) config('telpo.adb.connect_timeout', 25));
        if (! preg_match('/(connected to|already connected)/i', $out)) {
            $this->finish($command, DeviceCommand::UNREACHABLE, 'No respondió en '.$serial.': '.$this->firstLine($out));

            return;
        }

        [, $state] = Adb::run(['-s', $serial, 'get-state'], 15);
        if (str_contains($state, 'unauthorized')) {
            $this->finish($command, DeviceCommand::UNAUTHORIZED, 'El equipo no autoriza a este servidor (llaves adb).');
            Adb::run(['disconnect', $serial], 10);

            return;
        }
        if (trim($state) !== 'device') {
            $this->finish($command, DeviceCommand::UNREACHABLE, 'El equipo no está listo para adb ('.$this->firstLine($state).').');
            Adb::run(['disconnect', $serial], 10);

            return;
        }

        try {
            $this->execute($command, $serial);
        } finally {
            Adb::run(['disconnect', $serial], 10);
        }
    }

    private function execute(DeviceCommand $command, string $serial): void
    {
        $package = (string) config('telpo.kiosk_app_package');
        $activity = (string) config('telpo.adb.activity');
        $sh = fn (string $cmd, int $timeout = 20) => Adb::run(['-s', $serial, 'shell', $cmd], $timeout);

        switch ($command->action) {
            case 'status':
                [$code, $out] = $sh(RemoteActions::statusScript($package), 30);
                $status = RemoteActions::parseStatus($out);
                if ($code !== 0 && $status['airplane_mode'] === null && $status['uptime_s'] === null) {
                    $this->finish($command, DeviceCommand::FAILED, 'No se pudo leer el estado: '.$this->firstLine($out));

                    return;
                }
                $command->result = $status;
                $this->finish($command, DeviceCommand::SUCCESS, 'Estado leído.');

                return;

            case 'reboot':
                // La conexion se corta al reiniciar: eso es lo esperado.
                $sh('reboot', 15);
                $this->finish($command, DeviceCommand::SUCCESS, 'Orden de reinicio enviada. Tarda 1 a 2 minutos en volver.');

                return;

            case 'poweroff':
                [, $out] = $sh('reboot -p', 15);
                if (preg_match('/(not found|permission denied|inaccessible|error)/i', $out)) {
                    [, $out] = $sh('svc power shutdown', 15);
                }
                $this->finish($command, DeviceCommand::SUCCESS, 'Orden de apagado enviada. Hay que encenderla a mano con el botón.');

                return;

            case 'airplane_cycle':
                // Se lanza dentro del equipo (nohup) para que termine aunque la conexion se corte al activar el modo avion.
                $sh("nohup sh -c 'cmd connectivity airplane-mode enable; sleep 5; cmd connectivity airplane-mode disable' >/dev/null 2>&1 &", 15);
                $this->finish($command, DeviceCommand::SUCCESS, 'Modo avión por 5 segundos enviado. La unidad pierde red un momento y vuelve sola.');

                return;

            case 'airplane_off':
                [, $out] = $sh('cmd connectivity airplane-mode disable');
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : 'Modo avión desactivado.');

                return;

            case 'wifi_on':
            case 'wifi_off':
                $on = $command->action === 'wifi_on';
                [, $out] = $sh('svc wifi '.($on ? 'enable' : 'disable'));
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : ($on ? 'Wi-Fi encendido.' : 'Wi-Fi apagado.'));

                return;

            case 'data_on':
            case 'data_off':
                $on = $command->action === 'data_on';
                [, $out] = $sh('svc data '.($on ? 'enable' : 'disable'));
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : ($on ? 'Datos móviles encendidos.' : 'Datos móviles apagados.'));

                return;

            case 'open_kiosk':
                [, $out] = $sh('am start -n '.$activity);
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : 'Kiosko abierto.');

                return;

            case 'restart_app':
                $sh('am force-stop '.$package);
                sleep(2);
                [, $out] = $sh('am start -n '.$activity);
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : 'Kiosko reiniciado.');

                return;

            case 'screen_wake':
            case 'screen_sleep':
                $wake = $command->action === 'screen_wake';
                [, $out] = $sh('input keyevent '.($wake ? 'KEYCODE_WAKEUP' : 'KEYCODE_SLEEP'));
                $this->finish($command, $this->failed($out) ? DeviceCommand::FAILED : DeviceCommand::SUCCESS, $this->failed($out) ? 'No se pudo: '.$this->firstLine($out) : ($wake ? 'Pantalla encendida.' : 'Pantalla apagada.'));

                return;
        }

        $this->finish($command, DeviceCommand::FAILED, 'Acción no implementada.');
    }

    /** Salida de shell que indica que el comando no se pudo ejecutar. */
    private function failed(string $out): bool
    {
        return (bool) preg_match('/(not found|permission denied|exception|error:|unknown command|inaccessible|securityexception)/i', $out);
    }

    private function finish(DeviceCommand $command, string $status, string $message): void
    {
        $command->status = $status;
        $command->message = mb_substr($message, 0, 480);
        $command->finished_at = now();
        $command->save();
    }

    private function firstLine(string $text): string
    {
        $line = trim(strtok(trim($text), "\n") ?: '');

        return $line === '' ? 'sin respuesta' : mb_substr($line, 0, 160);
    }
}

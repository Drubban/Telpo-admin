<?php

namespace App\Services;

use App\Models\AppUpdate;
use App\Models\AppUpdateRun;
use App\Models\Device;

/**
 * Pone en cola las instalaciones de una actualizacion. Lo usan la web (boton Instalar) y el
 * despachador de programaciones, para que las dos apliquen exactamente las mismas reglas.
 */
class UpdateQueue
{
    /**
     * @param  string  $scope  selected | all | missing | failed | unreachable
     * @param  list<int>  $deviceIds  obligatorio con scope=selected; con otro alcance limita a esas unidades
     * @return array{queued: int, skipped_active: int, without_ip: int}
     */
    public function enqueue(AppUpdate $update, string $scope, array $deviceIds = []): array
    {
        $latest = $update->runs()
            ->orderByDesc('id')
            ->limit(5000)
            ->get(['id', 'device_id', 'status'])
            ->unique('device_id')
            ->keyBy('device_id');

        $query = Device::query()->where('status', 'active')->whereNotNull('tailscale_ip');
        // Con ids se limita a esas unidades sea cual sea el alcance (programaciones para unidades elegidas).
        if ($scope === 'selected' || $deviceIds !== []) {
            $query->whereIn('id', $deviceIds);
        }
        $devices = $query->get(['id', 'unit_number', 'tailscale_ip', 'app_version_code']);

        $skippedActive = 0;
        $rows = [];
        foreach ($devices as $device) {
            $status = $latest->get($device->id)?->status;

            if (in_array($status, AppUpdateRun::ACTIVE, true)) {
                $skippedActive++;
                continue;
            }
            $alreadyOk = $status === AppUpdateRun::SUCCESS
                || ($update->version_code !== null && $device->app_version_code !== null && $device->app_version_code >= $update->version_code);
            if (in_array($scope, ['missing', 'unreachable'], true) && $alreadyOk) {
                continue;
            }
            if ($scope === 'failed' && ! in_array($status, AppUpdateRun::RETRYABLE, true)) {
                continue;
            }
            // Reintento de programacion: solo las unidades que no respondieron.
            if ($scope === 'unreachable' && $status !== AppUpdateRun::UNREACHABLE) {
                continue;
            }

            $rows[] = [
                'app_update_id' => $update->id,
                'device_id' => $device->id,
                'ip' => $device->tailscale_ip,
                'status' => AppUpdateRun::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        $noIp = ($scope === 'selected' || $deviceIds !== [])
            ? max(0, count($deviceIds) - $devices->count())
            : Device::query()->where('status', 'active')->whereNull('tailscale_ip')->count();

        if ($rows !== []) {
            AppUpdateRun::insert($rows);
        }

        return ['queued' => count($rows), 'skipped_active' => $skippedActive, 'without_ip' => $noIp];
    }
}

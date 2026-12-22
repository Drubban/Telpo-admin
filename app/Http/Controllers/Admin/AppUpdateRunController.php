<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\InstallUpdateRequest;
use App\Models\AppUpdate;
use App\Models\AppUpdateRun;
use App\Models\AuditLog;
use App\Models\Device;
use App\Support\Adb;
use App\Support\UpdateWorkers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Instalaciones de una actualizacion: estado por equipo, encolar y cancelar. */
class AppUpdateRunController extends Controller
{
    /** Ultimo intento de cada equipo para esta actualizacion. */
    public function index(AppUpdate $update): JsonResponse
    {
        AppUpdateRun::reapStale();

        $runs = $this->latestRuns($update);
        $summary = array_fill_keys(
            [AppUpdateRun::PENDING, AppUpdateRun::RUNNING, AppUpdateRun::SUCCESS, AppUpdateRun::FAILED, AppUpdateRun::UNREACHABLE, AppUpdateRun::UNAUTHORIZED, AppUpdateRun::CANCELLED],
            0
        );
        foreach ($runs as $run) {
            $summary[$run->status] = ($summary[$run->status] ?? 0) + 1;
        }

        return response()->json([
            'data' => $runs->map(fn (AppUpdateRun $r) => [
                'device_id' => $r->device ? $r->device->getRouteKey() : null,
                'status' => $r->status,
                'message' => $r->message,
                'ip' => $r->ip,
                'installed_version_name' => $r->installed_version_name,
                'installed_version_code' => $r->installed_version_code,
                'started_at' => $r->started_at?->toIso8601String(),
                'finished_at' => $r->finished_at?->toIso8601String(),
            ])->values(),
            'summary' => $summary,
            'active' => ($summary[AppUpdateRun::PENDING] + $summary[AppUpdateRun::RUNNING]),
        ]);
    }

    public function store(InstallUpdateRequest $request, AppUpdate $update): JsonResponse
    {
        $version = Cache::remember('telpo.adb.version', 60, fn () => Adb::version());
        if ($version === null) {
            return response()->json([
                'message' => 'adb no está disponible en el servidor. Revisa TELPO_ADB_PATH en el .env ('.Adb::binary().').',
            ], 422);
        }

        $scope = $request->validated('scope');
        $latest = $this->latestRuns($update)->keyBy('device_id');

        $query = Device::query()->where('status', 'active')->whereNotNull('tailscale_ip');
        if ($scope === 'selected') {
            $query->whereIn('id', $request->deviceIds());
        }
        $devices = $query->get(['id', 'unit_number', 'tailscale_ip', 'app_version_code']);

        $skippedActive = 0;
        $rows = [];
        foreach ($devices as $device) {
            $last = $latest->get($device->id);
            $status = $last?->status;

            if (in_array($status, AppUpdateRun::ACTIVE, true)) {
                $skippedActive++;
                continue;
            }
            if ($scope === 'missing') {
                $alreadyOk = $status === AppUpdateRun::SUCCESS
                    || ($update->version_code !== null && $device->app_version_code !== null && $device->app_version_code >= $update->version_code);
                if ($alreadyOk) {
                    continue;
                }
            }
            if ($scope === 'failed' && ! in_array($status, AppUpdateRun::RETRYABLE, true)) {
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

        // Equipos elegidos que no tienen IP (no entraron en la consulta).
        $noIp = $scope === 'selected'
            ? max(0, count($request->deviceIds()) - $devices->count())
            : Device::query()->where('status', 'active')->whereNull('tailscale_ip')->count();

        $started = true;
        if ($rows !== []) {
            AppUpdateRun::insert($rows);
            $started = UpdateWorkers::spawn($update->id, count($rows));
            AuditLog::record('app_update_install_requested', $request->user()->id, $update->getRouteKey(), [
                'scope' => $scope, 'devices' => count($rows), 'version' => $update->version_name,
            ], $request->ip());
        }

        return response()->json([
            'queued' => count($rows),
            'skipped_active' => $skippedActive,
            'without_ip' => $noIp,
            'workers_started' => $started,
            'hint' => $started ? null : 'No se pudo iniciar el proceso en segundo plano. Corre en el servidor: php artisan telpo:run-updates '.$update->id,
        ]);
    }

    /** Cancela las pendientes (las que ya se estan instalando terminan solas). */
    public function cancel(Request $request, AppUpdate $update): JsonResponse
    {
        $count = $update->runs()->where('status', AppUpdateRun::PENDING)->update([
            'status' => AppUpdateRun::CANCELLED,
            'message' => 'Cancelada antes de iniciar.',
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
        AuditLog::record('app_update_cancelled', $request->user()->id, $update->getRouteKey(), ['cancelled' => $count], $request->ip());

        return response()->json(['cancelled' => $count]);
    }

    /** @return \Illuminate\Support\Collection<int, AppUpdateRun> */
    private function latestRuns(AppUpdate $update)
    {
        return $update->runs()
            ->with('device:id,unit_number')
            ->orderByDesc('id')
            ->limit(5000)
            ->get()
            ->unique('device_id')
            ->values();
    }
}

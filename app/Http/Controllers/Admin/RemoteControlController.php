<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceCommand;
use App\Support\Adb;
use App\Support\BumpVolume;
use App\Support\RemoteActions;
use App\Support\UpdateWorkers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** Panel de control remoto: elegir una Telpo y mandarle ordenes por adb (lista cerrada de acciones). */
class RemoteControlController extends Controller
{
    public function index(): JsonResponse
    {
        $devices = Device::query()
            ->where('status', 'active')
            ->orderByRaw('(CASE WHEN devices.tailscale_ip IS NULL THEN 1 ELSE 0 END) ASC')
            ->orderBy('unit_number')->orderBy('id')
            ->get(['id', 'unit_number', 'label', 'tailscale_ip', 'app_version', 'last_seen_at', 'bump_volume']);

        return response()->json([
            'data' => $devices->map(fn (Device $d) => [
                'id' => $d->getRouteKey(),
                'unit_number' => $d->unit_number,
                'label' => $d->label,
                'tailscale_ip' => $d->tailscale_ip,
                'app_version' => $d->app_version,
                'online' => $d->isOnline(),
                'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                'bump_volume' => $d->bump_volume,
            ])->values(),
            'actions' => collect(RemoteActions::ACTIONS)->map(fn ($a, $key) => ['key' => $key] + $a)->values(),
            'bump_volume_global' => BumpVolume::global(),
            'adb_ready' => Cache::remember('telpo.adb.version', 60, fn () => Adb::version()) !== null,
        ]);
    }

    /** Ultimas ordenes de una unidad y el ultimo estado leido. */
    public function show(Device $device): JsonResponse
    {
        DeviceCommand::reapStale();

        $recent = DeviceCommand::query()->where('device_id', $device->id)->orderByDesc('id')->limit(15)->get();
        $lastStatus = DeviceCommand::query()
            ->where('device_id', $device->id)->where('action', 'status')->where('status', DeviceCommand::SUCCESS)
            ->orderByDesc('id')->first();

        return response()->json([
            'recent' => $recent->map(fn (DeviceCommand $c) => $this->present($c))->values(),
            'last_status' => $lastStatus ? $this->present($lastStatus) : null,
            'bump_volume' => $device->bump_volume,
        ]);
    }

    public function store(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'string', Rule::in(RemoteActions::keys())]]);

        if (Cache::remember('telpo.adb.version', 60, fn () => Adb::version()) === null) {
            return response()->json([
                'message' => 'adb no está disponible en el servidor. Revisa TELPO_ADB_PATH en el .env ('.Adb::binary().').',
            ], 422);
        }
        if (! Adb::isTailscaleIp($device->tailscale_ip)) {
            return response()->json(['message' => 'Esta unidad no tiene IP de Tailscale. Captúrala en Actualizaciones.'], 422);
        }

        DeviceCommand::reapStale();
        if (DeviceCommand::where('device_id', $device->id)->whereIn('status', DeviceCommand::ACTIVE)->exists()) {
            return response()->json(['message' => 'Esta unidad ya tiene una orden en curso. Espera a que termine.'], 409);
        }

        $command = DeviceCommand::create([
            'device_id' => $device->id,
            'action' => $data['action'],
            'status' => DeviceCommand::PENDING,
            'ip' => $device->tailscale_ip,
            'created_by' => $request->user()->id,
        ]);
        AuditLog::record('device_remote_command', $request->user()->id, $device->getRouteKey(), [
            'action' => $data['action'], 'unit' => $device->unit_number,
        ], $request->ip());

        $started = UpdateWorkers::spawnCommands(1);

        return response()->json([
            'command' => $this->present($command),
            'worker_started' => $started,
            'hint' => $started ? null : 'No se pudo iniciar el proceso en segundo plano. Corre en el servidor: php artisan telpo:run-commands',
        ], 202);
    }

    public function command(DeviceCommand $command): JsonResponse
    {
        DeviceCommand::reapStale();

        return response()->json($this->present($command->fresh()));
    }

    /** Volumen del aviso solo para esta unidad (null = usa el general). */
    public function setBumpVolume(Request $request, Device $device): JsonResponse
    {
        $request->validate(['volume' => ['nullable', 'integer', 'min:'.BumpVolume::MIN, 'max:'.BumpVolume::MAX]]);
        $volume = BumpVolume::normalize($request->input('volume'));

        Device::query()->whereKey($device->id)->update(['bump_volume' => $volume]);
        AuditLog::record('bump_volume_device', $request->user()->id, $device->getRouteKey(), ['volume' => $volume], $request->ip());

        return response()->json(['bump_volume' => $volume]);
    }

    private function present(DeviceCommand $c): array
    {
        return [
            'id' => $c->getRouteKey(),
            'action' => $c->action,
            'label' => RemoteActions::ACTIONS[$c->action]['label'] ?? $c->action,
            'status' => $c->status,
            'message' => $c->message,
            'result' => $c->result,
            'created_at' => $c->created_at?->toIso8601String(),
            'finished_at' => $c->finished_at?->toIso8601String(),
        ];
    }
}

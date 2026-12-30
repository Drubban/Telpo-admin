<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceLiveOrder;
use App\Models\DeviceLivePosition;
use App\Support\Hid;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ubicacion en vivo de unidades elegidas. La pagina llama a poll() cada 5 s mientras esta abierta: eso
 * renueva la orden (que caduca sola) y devuelve lo ultimo que mando cada unidad. Si la pagina se cierra,
 * las ordenes caducan y las Telpo dejan de mandar posiciones.
 */
class LiveLocationController extends Controller
{
    private const MAX_UNITS = 25;

    public function poll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_UNITS],
            'device_ids.*' => ['string', 'max:40'],
        ]);

        $ids = [];
        foreach ($data['device_ids'] as $hash) {
            $id = Hid::decode(Device::HASH_SCOPE, $hash);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $devices = Device::query()->where('status', 'active')->whereIn('id', $ids)->get(['id', 'unit_number', 'label', 'last_seen_at'])->keyBy('id');
        $ids = $devices->keys()->all();

        $now = CarbonImmutable::now('UTC');
        $existing = DeviceLiveOrder::query()->whereIn('device_id', $ids)->where('ends_at', '>', $now)->pluck('device_id')->all();
        $ends = $now->addSeconds(DeviceLiveOrder::TTL_S);

        foreach ($ids as $id) {
            if (in_array($id, $existing, true)) {
                DeviceLiveOrder::query()->where('device_id', $id)->update(['ends_at' => $ends, 'updated_at' => $now]);
            } else {
                // Orden nueva (o vencida): empieza desde cero para saber si la unidad ya respondio a ella.
                DeviceLiveOrder::query()->updateOrCreate(['device_id' => $id], [
                    'started_at' => $now, 'ends_at' => $ends, 'requested_by' => $request->user()->id,
                ]);
            }
        }

        $new = array_values(array_diff($ids, $existing));
        if ($new !== []) {
            AuditLog::record('live_location_started', $request->user()->id, null, [
                'units' => $devices->only($new)->pluck('unit_number')->values()->all(),
            ], $request->ip());
        }

        $positions = DeviceLivePosition::query()->whereIn('device_id', $ids)->get()->keyBy('device_id');
        $orders = DeviceLiveOrder::query()->whereIn('device_id', $ids)->get()->keyBy('device_id');

        $rows = [];
        foreach ($devices as $device) {
            $p = $positions->get($device->id);
            $started = $orders->get($device->id)?->started_at;
            // La posicion cuenta como "de esta consulta" solo si llego despues de que empezo la orden.
            $fresh = $p?->received_at !== null && $started !== null && $p->received_at->gte($started);
            $rows[] = [
                'id' => $device->getRouteKey(),
                'unit_number' => $device->unit_number,
                'label' => $device->label,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
                'responded' => $fresh,
                'status' => $fresh ? $p->status : null,
                'latitude' => $fresh ? $p->latitude : null,
                'longitude' => $fresh ? $p->longitude : null,
                'accuracy_m' => $fresh && $p->accuracy_m !== null ? round($p->accuracy_m) : null,
                'speed_kmh' => $fresh && $p->speed_mps !== null ? (int) round($p->speed_mps * 3.6) : null,
                'bearing' => $fresh ? $p->bearing : null,
                'provider' => $fresh ? $p->provider : null,
                'fix_age_s' => $fresh && $p->fix_at !== null ? max(0, (int) $p->fix_at->diffInSeconds($now, false)) : null,
                'received_age_s' => $fresh ? max(0, (int) $p->received_at->diffInSeconds($now, false)) : null,
            ];
        }

        return response()->json(['data' => $rows, 'server_time' => $now->toIso8601String()]);
    }

    /** Deja de pedir la posicion (al cerrar la vista o pulsar Detener). Las ordenes caducan solas de todos modos. */
    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_ids' => ['nullable', 'array', 'max:'.self::MAX_UNITS],
            'device_ids.*' => ['string', 'max:40'],
        ]);
        $ids = [];
        foreach ($data['device_ids'] ?? [] as $hash) {
            $id = Hid::decode(Device::HASH_SCOPE, $hash);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $query = DeviceLiveOrder::query();
        $deleted = ($ids === [] ? $query : $query->whereIn('device_id', $ids))->delete();

        return response()->json(['stopped' => $deleted]);
    }
}

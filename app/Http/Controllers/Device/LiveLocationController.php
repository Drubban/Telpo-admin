<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceLiveOrder;
use App\Models\DeviceLivePosition;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Posicion en vivo de la Telpo: la manda cada ~5 s SOLO mientras la web tiene una orden activa para esa
 * unidad. La respuesta dice cuanto tiempo mas se sigue pidiendo (0 = ya no; la app deja de mandar).
 */
class LiveLocationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fix' => ['nullable', 'array'],
            'fix.lat' => ['required_with:fix', 'numeric', 'between:-90,90'],
            'fix.lng' => ['required_with:fix', 'numeric', 'between:-180,180'],
            'fix.acc' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'fix.spd' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'fix.brg' => ['nullable', 'integer', 'between:0,359'],
            'fix.prov' => ['nullable', 'in:gps,net,last'],
            // Antiguedad de la lectura al momento de enviarla (la hora del equipo puede estar mal puesta).
            'fix.age_ms' => ['nullable', 'integer', 'min:0', 'max:3600000'],
            'reason' => ['nullable', 'in:no_fix,no_permission,location_off'],
        ]);

        /** @var Device $device */
        $device = $request->attributes->get('device');

        $left = DeviceLiveOrder::secondsLeft($device->id);
        if ($left === null) {
            // Nadie lo esta viendo: no se guarda nada y la app deja de mandar.
            return response()->json(['live' => null]);
        }

        $now = CarbonImmutable::now('UTC');
        $fix = $data['fix'] ?? null;

        if ($fix !== null) {
            DeviceLivePosition::query()->updateOrCreate(['device_id' => $device->id], [
                'latitude' => (float) $fix['lat'],
                'longitude' => (float) $fix['lng'],
                'accuracy_m' => isset($fix['acc']) ? (float) $fix['acc'] : null,
                'speed_mps' => isset($fix['spd']) ? (float) $fix['spd'] : null,
                'bearing' => $fix['brg'] ?? null,
                'provider' => $fix['prov'] ?? 'gps',
                'status' => 'ok',
                'fix_at' => $now->subMilliseconds((int) ($fix['age_ms'] ?? 0)),
                'received_at' => $now,
            ]);
        } else {
            // Sin posicion: se conserva la ultima conocida y se anota el motivo.
            DeviceLivePosition::query()->updateOrCreate(['device_id' => $device->id], [
                'status' => $data['reason'] ?? 'no_fix',
                'received_at' => $now,
            ]);
        }

        return response()->json(['live' => ['ends_in_s' => $left]]);
    }
}

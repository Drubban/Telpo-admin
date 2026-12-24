<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\BumpRecording;
use App\Models\Device;
use App\Support\Geo;
use App\Support\Hid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Recibe por lotes lo que graba la Telpo durante un recorrido: la traza del GPS y los golpes del
 * acelerometro. Es idempotente: si la app reenvia un lote (por ejemplo, perdio la respuesta) no se
 * duplica nada, porque (grabacion, hora) es unico.
 */
class RecordingController extends Controller
{
    private const MAX_POINTS = 600;

    private const MAX_HITS = 300;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'recording_id' => ['required', 'string', 'max:40'],
            'points' => ['nullable', 'array', 'max:'.self::MAX_POINTS],
            'points.*.t' => ['required', 'integer', 'min:1'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.spd' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'points.*.brg' => ['nullable', 'integer', 'between:0,359'],
            'points.*.acc' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'hits' => ['nullable', 'array', 'max:'.self::MAX_HITS],
            'hits.*.t' => ['required', 'integer', 'min:1'],
            'hits.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'hits.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'hits.*.brg' => ['nullable', 'integer', 'between:0,359'],
            'hits.*.kmh' => ['nullable', 'integer', 'between:0,300'],
            'hits.*.p2p' => ['required', 'numeric', 'min:0', 'max:200'],
            'hits.*.up' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'hits.*.down' => ['nullable', 'numeric', 'min:0', 'max:200'],
            'hits.*.src' => ['nullable', 'in:m'], // m = marcado a mano con el boton TOPE
            // Horas de toques manuales que el operador deshizo.
            'undo' => ['nullable', 'array', 'max:100'],
            'undo.*' => ['integer', 'min:1'],
            // Diagnostico de la unidad (solo numeros y banderas; la web lo muestra para explicar por que no salen golpes).
            'diag' => ['nullable', 'array'],
            'diag.sensor' => ['nullable', 'boolean'],
            'diag.samples' => ['nullable', 'integer', 'min:0'],
            'diag.hz' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'diag.max_v' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'diag.detected' => ['nullable', 'integer', 'min:0'],
            'diag.saved' => ['nullable', 'integer', 'min:0'],
            'diag.no_fix' => ['nullable', 'integer', 'min:0'],
            'diag.speed_out' => ['nullable', 'integer', 'min:0'],
            'diag.last_kmh' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'diag.manual' => ['nullable', 'integer', 'min:0'],
        ]);

        /** @var Device $device */
        $device = $request->attributes->get('device');

        $id = Hid::decode(BumpRecording::HASH_SCOPE, $data['recording_id']);
        $recording = $id === null ? null : BumpRecording::query()->where('device_id', $device->id)->find($id);
        if ($recording === null) {
            // La app borra lo pendiente de una grabacion que el servidor no conoce.
            return response()->json(['ok' => false, 'message' => 'Grabacion desconocida.'], 404);
        }

        $points = [];
        foreach ($data['points'] ?? [] as $p) {
            $points[] = [
                'recording_id' => $recording->id,
                't_ms' => (int) $p['t'],
                'latitude' => (float) $p['lat'],
                'longitude' => (float) $p['lng'],
                'speed_mps' => isset($p['spd']) ? (float) $p['spd'] : null,
                'bearing' => $p['brg'] ?? null,
                'accuracy' => isset($p['acc']) ? (float) $p['acc'] : null,
            ];
        }

        $hits = [];
        foreach ($data['hits'] ?? [] as $h) {
            $hits[] = [
                'recording_id' => $recording->id,
                't_ms' => (int) $h['t'],
                'latitude' => (float) $h['lat'],
                'longitude' => (float) $h['lng'],
                'bearing' => $h['brg'] ?? null,
                'speed_kmh' => $h['kmh'] ?? null,
                'p2p' => (float) $h['p2p'],
                'peak_up' => (float) ($h['up'] ?? 0),
                'peak_down' => (float) ($h['down'] ?? 0),
                'source' => ($h['src'] ?? null) === 'm' ? 'manual' : 'sensor',
            ];
        }

        $undo = array_map('intval', $data['undo'] ?? []);

        DB::transaction(function () use ($points, $hits, $undo, $recording) {
            foreach (array_chunk($points, 200) as $chunk) {
                DB::table('bump_recording_points')->insertOrIgnore($chunk);
            }
            foreach (array_chunk($hits, 100) as $chunk) {
                DB::table('bump_recording_hits')->insertOrIgnore($chunk);
            }
            // Despues de insertar: si el toque y su "deshacer" llegan en el mismo lote, tambien se descarta.
            if ($undo !== []) {
                DB::table('bump_recording_hits')
                    ->where('recording_id', $recording->id)
                    ->where('source', 'manual')
                    ->where('status', 'new')
                    ->whereIn('t_ms', $undo)
                    ->update(['status' => 'discarded']);
            }
        });

        if (! empty($data['diag'])) {
            $diag = Arr::only($data['diag'], ['sensor', 'samples', 'hz', 'max_v', 'detected', 'saved', 'no_fix', 'speed_out', 'last_kmh', 'manual']);
            $recording->forceFill(['diag' => json_encode($diag)])->save();
        }

        return response()->json(['ok' => true, 'points' => count($points), 'hits' => count($hits), 'active' => $recording->isRunning()]);
    }
}

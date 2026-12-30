<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\BumpRecording;
use App\Models\Device;
use App\Models\DeviceLiveOrder;
use App\Support\BumpVolume;
use App\Support\Ms;
use App\Support\SyncCommand;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pulso ligero de la Telpo (cada ~2 minutos): marca al equipo como conectado y le dice si hay una
 * orden de "Sincronizar ahora" pendiente. Pesa unos cientos de bytes; no lleva eventos ni consumo.
 */
class PulseController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['sync_seq_done' => ['nullable', 'integer', 'min:0']]);

        /** @var Device $device */
        $device = $request->attributes->get('device');
        $now = CarbonImmutable::now('UTC');
        $seq = SyncCommand::seq();
        $done = (int) $request->input('sync_seq_done', 0);

        $updates = ['last_seen_at' => $now, 'last_ip' => $request->ip()];
        if ($done > (int) $device->sync_seq_acked) {
            // Nunca se acepta mas de lo que la web pidio.
            $updates['sync_seq_acked'] = min($done, $seq);
        }
        Device::query()->whereKey($device->id)->update($updates);

        return response()->json([
            'sync_seq' => $seq,
            'server_time_ms' => Ms::of($now),
            // Grabacion de recorrido pedida desde la web (null = no grabar). Se manda "segundos que
            // faltan" y no una hora, para no depender de que el reloj del equipo este bien.
            'recording' => $this->activeRecording($device, $now),
            // Ajustes de la web para la Telpo (volumen del aviso de tope). null = sin ajuste.
            'settings' => BumpVolume::payload($device),
            // Ubicacion en vivo pedida desde la web (null = no mandar posiciones).
            'live' => $this->liveOrder($device),
        ]);
    }

    /** @return array{id: string, ends_in_s: int}|null */
    private function activeRecording(Device $device, CarbonImmutable $now): ?array
    {
        // Plan de degradacion: si la tabla aun no existe (falta correr migrate) o la consulta falla, el
        // pulso sigue funcionando igual y simplemente no hay orden de grabar.
        try {
            $rec = BumpRecording::query()
                ->where('device_id', $device->id)
                ->where('status', BumpRecording::ACTIVE)
                ->where('ends_at', '>', $now)
                ->latest('id')
                ->first();
        } catch (QueryException $e) {
            report($e);

            return null;
        }

        return $rec === null ? null : [
            'id' => $rec->getRouteKey(),
            'ends_in_s' => max(1, (int) $now->diffInSeconds($rec->ends_at, false)),
        ];
    }

    /** @return array{ends_in_s: int}|null */
    private function liveOrder(Device $device): ?array
    {
        // Si la tabla aun no existe (falta migrate), el pulso sigue igual y simplemente no hay orden.
        try {
            $left = DeviceLiveOrder::secondsLeft($device->id);
        } catch (QueryException $e) {
            report($e);

            return null;
        }

        return $left === null ? null : ['ends_in_s' => $left];
    }
}

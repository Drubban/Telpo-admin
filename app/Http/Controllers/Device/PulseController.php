<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Support\Ms;
use App\Support\SyncCommand;
use Carbon\CarbonImmutable;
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

        return response()->json(['sync_seq' => $seq, 'server_time_ms' => Ms::of($now)]);
    }
}

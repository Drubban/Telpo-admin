<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\TailscaleImportRequest;
use App\Models\AuditLog;
use App\Models\Device;
use App\Support\TailscaleCsv;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Asigna la IP de Tailscale a cada equipo a partir del CSV de Tailscale. El nombre de la maquina
 * ("132-citrus") indica la unidad. Sin "apply" solo muestra la vista previa. Una IP que la propia
 * Telpo reporto hace poco no se pisa con el CSV: la app es la fuente mas confiable.
 */
class TailscaleImportController extends Controller
{
    private const APP_IP_FRESH_DAYS = 30;

    public function __invoke(TailscaleImportRequest $request): JsonResponse
    {
        try {
            $rows = TailscaleCsv::parse($request->file('file')->getRealPath());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['file' => [$e->getMessage()]]], 422);
        }

        $devices = Device::query()->where('status', 'active')
            ->get(['id', 'unit_number', 'tailscale_ip', 'tailscale_ip_source', 'tailscale_ip_at']);
        $byUnit = [];
        foreach ($devices as $device) {
            $key = mb_strtolower(trim((string) $device->unit_number));
            if ($key !== '') {
                $byUnit[$key][] = $device;
            }
        }

        // Agrupa las filas del CSV por unidad; si una unidad aparece varias veces gana la que esta en linea.
        $unmatched = [];
        $perUnit = [];
        foreach ($rows as $row) {
            $key = $row['unit'] ?? mb_strtolower($row['name']);
            if ($row['unit'] === null && ! isset($byUnit[$key])) {
                $unmatched[] = ['name' => $row['name'], 'ip' => $row['ip'], 'reason' => 'El nombre no indica una unidad'];
                continue;
            }
            $perUnit[$key][] = $row;
        }

        $matched = [];
        $ambiguous = [];
        $toApply = [];
        foreach ($perUnit as $unit => $candidates) {
            usort($candidates, fn ($a, $b) => [$b['online'], (string) $b['last_seen']] <=> [$a['online'], (string) $a['last_seen']]);
            $best = $candidates[0];
            if (count($candidates) > 1 && $candidates[1]['online'] === $best['online'] && $candidates[1]['last_seen'] === $best['last_seen']) {
                $ambiguous[] = ['unit' => (string) $unit, 'name' => implode(', ', array_column($candidates, 'name')), 'reason' => 'Hay varias máquinas de Tailscale con esa unidad'];
                continue;
            }

            // Por el numero de unidad ("132") o, si la web guarda el nombre completo, por "132-citrus".
            $found = $byUnit[(string) $unit] ?? $byUnit[mb_strtolower($best['name'])] ?? [];
            if (count($found) === 0) {
                $unmatched[] = ['name' => $best['name'], 'ip' => $best['ip'], 'reason' => "No hay un equipo con la unidad {$unit} en la web"];
                continue;
            }
            if (count($found) > 1) {
                $ambiguous[] = ['unit' => (string) $unit, 'name' => $best['name'], 'reason' => 'Hay varios equipos con esa unidad en la web'];
                continue;
            }

            /** @var Device $device */
            $device = $found[0];
            $protected = $device->tailscale_ip_source === 'app'
                && $device->tailscale_ip_at !== null
                && Carbon::parse($device->tailscale_ip_at)->gt(now()->subDays(self::APP_IP_FRESH_DAYS))
                && $device->tailscale_ip !== $best['ip'];
            $changes = $device->tailscale_ip !== $best['ip'] && ! $protected;

            $matched[] = [
                'unit' => (string) $unit,
                'name' => $best['name'],
                'ip' => $best['ip'],
                'current_ip' => $device->tailscale_ip,
                'status' => $protected ? 'protected' : ($changes ? 'change' : 'same'),
            ];
            if ($changes) {
                $toApply[] = [$device, $best['ip']];
            }
        }

        $applied = 0;
        if ($request->boolean('apply') && $toApply !== []) {
            DB::transaction(function () use ($toApply, &$applied) {
                foreach ($toApply as [$device, $ip]) {
                    Device::withTrashed()->where('tailscale_ip', $ip)->where('id', '!=', $device->id)
                        ->update(['tailscale_ip' => null, 'tailscale_ip_source' => null, 'tailscale_ip_at' => null]);
                    $device->tailscale_ip = $ip;
                    $device->tailscale_ip_source = 'csv';
                    $device->tailscale_ip_at = now();
                    $device->save();
                    $applied++;
                }
            });
            AuditLog::record('tailscale_ips_imported', $request->user()->id, null, ['applied' => $applied], $request->ip());
        }

        $matchedUnits = array_column($matched, 'unit');
        $withoutIp = $devices->filter(fn (Device $d) => $d->tailscale_ip === null && ! in_array(mb_strtolower(trim((string) $d->unit_number)), $matchedUnits, true))->count();

        return response()->json([
            'applied' => $applied,
            'dry_run' => ! $request->boolean('apply'),
            'matched' => $matched,
            'unmatched' => $unmatched,
            'ambiguous' => $ambiguous,
            'devices_without_ip' => $withoutIp,
        ]);
    }
}

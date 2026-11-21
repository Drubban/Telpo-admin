<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\SpeedBump;
use App\Support\BillingCycle;
use App\Support\Hid;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registro permanente de pasos por topes: unidad, tope, fecha y hora, velocidad al pasar y que
 * vez del dia fue (una unidad pasa un mismo tope hasta ~8 veces al dia).
 */
class BumpPassController extends Controller
{
    public function index(Request $request): Response
    {
        $v = $request->validate([
            'device' => ['nullable', 'string', 'max:40'],
            'bump' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'min_speed' => ['nullable', 'integer', 'min:0', 'max:400'],
            'format' => ['nullable', 'in:json,csv'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $tz = BillingCycle::timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $fromDay = $v['from'] ?? $today->subDays(6)->toDateString();
        $toDay = $v['to'] ?? $today->toDateString();

        // "Vez N del dia": se numera sobre TODOS los pasos del dia (no solo los filtrados).
        $numbered = DB::table('bump_passes')
            ->selectRaw('bump_passes.*, ROW_NUMBER() OVER (PARTITION BY device_id, COALESCE(speed_bump_id, 0), COALESCE(bump_name, \'\'), local_day ORDER BY passed_at, id) AS pass_no')
            ->whereBetween('local_day', [$fromDay, $toDay]);

        $query = DB::query()->fromSub($numbered, 'p')
            ->leftJoin('devices as d', 'd.id', '=', 'p.device_id')
            ->select('p.*', 'd.unit_number as current_unit', 'd.imei as imei');

        if (! empty($v['device'])) {
            $query->where('p.device_id', Hid::decode(Device::HASH_SCOPE, $v['device']) ?? 0);
        }
        if (! empty($v['bump'])) {
            $query->where('p.speed_bump_id', Hid::decode(SpeedBump::HASH_SCOPE, $v['bump']) ?? 0);
        }
        if (isset($v['min_speed'])) {
            $query->where('p.speed_kmh', '>=', $v['min_speed']);
        }
        $query->orderByDesc('p.passed_at')->orderByDesc('p.id');

        $map = fn ($r) => [
            'id' => (int) $r->id,
            'unit' => $r->unit_number ?: $r->current_unit,
            'imei' => $r->imei,
            'device_id' => Hid::encode(Device::HASH_SCOPE, (int) $r->device_id),
            'bump_id' => $r->speed_bump_id,
            'bump_name' => $r->bump_name,
            'latitude' => $r->bump_latitude,
            'longitude' => $r->bump_longitude,
            'passed_at' => CarbonImmutable::parse($r->passed_at, 'UTC')->toIso8601String(),
            'speed_kmh' => $r->speed_kmh,
            'approach_kmh' => $r->approach_kmh,
            'min_distance_m' => $r->min_distance_m,
            'pass_no' => (int) $r->pass_no,
        ];

        if (($v['format'] ?? 'json') === 'csv') {
            return response()->streamDownload(function () use ($query, $map, $tz) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel abre bien los acentos
                fputcsv($out, ['Unidad', 'IMEI', 'Tope', 'Fecha', 'Hora', 'Velocidad al pasar (km/h)', 'Velocidad al aviso (km/h)', 'Vez del dia', 'Latitud tope', 'Longitud tope']);
                foreach ($query->cursor() as $row) {
                    $r = $map($row);
                    $local = CarbonImmutable::parse($r['passed_at'])->setTimezone($tz);
                    fputcsv($out, [$r['unit'], $r['imei'], $r['bump_name'], $local->format('Y-m-d'), $local->format('H:i:s'),
                        $r['speed_kmh'], $r['approach_kmh'], $r['pass_no'], $r['latitude'], $r['longitude']]);
                }
                fclose($out);
            }, "pasos_topes_{$fromDay}_{$toDay}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $page = $query->paginate((int) ($v['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'range' => ['from' => $fromDay, 'to' => $toDay],
        ]);
    }
}

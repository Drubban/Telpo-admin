<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Support\BillingCycle;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Topes por los que paso una Telpo en un rango de fechas, agrupados por tope, con la velocidad al
 * pasar y que vez del dia fue. Lee el registro permanente (bump_passes).
 */
class DeviceBumpPassController extends Controller
{
    public function __invoke(Request $request, Device $device): JsonResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $tz = BillingCycle::timezone();
        $today = CarbonImmutable::now($tz)->startOfDay();
        $fromDay = $v['from'] ?? $today->subDays(6)->toDateString();
        $toDay = $v['to'] ?? $today->toDateString();

        // La numeracion "vez N del dia" se calcula sobre todos los pasos del dia de este equipo.
        $numbered = DB::table('bump_passes')
            ->selectRaw('bump_passes.*, ROW_NUMBER() OVER (PARTITION BY COALESCE(speed_bump_id, 0), COALESCE(bump_name, \'\'), local_day ORDER BY passed_at, id) AS pass_no')
            ->where('device_id', $device->id)
            ->whereBetween('local_day', [$fromDay, $toDay]);

        $rows = DB::query()->fromSub($numbered, 'p')->orderByDesc('passed_at')->orderByDesc('id')->get();

        $iso = fn (?string $utc) => $utc ? CarbonImmutable::parse($utc, 'UTC')->toIso8601String() : null;

        $byBump = $rows->groupBy(fn ($r) => ($r->speed_bump_id ?? 0).'|'.($r->bump_name ?? ''))->map(function ($group) use ($iso) {
            $first = $group->first();
            $speeds = $group->pluck('speed_kmh')->filter(fn ($s) => $s !== null);

            return [
                'bump_id' => $first->speed_bump_id,
                'name' => $first->bump_name ?: 'Tope #'.($first->speed_bump_id ?? '?'),
                'latitude' => $first->bump_latitude,
                'longitude' => $first->bump_longitude,
                'passes' => $group->count(),
                'max_speed_kmh' => $speeds->isEmpty() ? null : (int) $speeds->max(),
                'avg_speed_kmh' => $speeds->isEmpty() ? null : (int) round($speeds->avg()),
                'first_at' => $iso($group->min('passed_at')),
                'last_at' => $iso($group->max('passed_at')),
            ];
        })->sortByDesc('passes')->values();

        $recent = $rows->take(60)->map(fn ($r) => [
            'name' => $r->bump_name ?: 'Tope #'.($r->speed_bump_id ?? '?'),
            'latitude' => $r->bump_latitude,
            'longitude' => $r->bump_longitude,
            'speed_kmh' => $r->speed_kmh,
            'approach_kmh' => $r->approach_kmh,
            'pass_no' => (int) $r->pass_no,
            'at' => $iso($r->passed_at),
        ])->values();

        return response()->json([
            'range' => ['from' => $fromDay, 'to' => $toDay],
            'total' => $rows->count(),
            'distinct' => $byBump->count(),
            'by_bump' => $byBump,
            'recent' => $recent,
        ]);
    }
}

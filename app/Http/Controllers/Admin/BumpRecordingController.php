<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BumpRecording;
use App\Models\Device;
use App\Models\SpeedBump;
use App\Support\BumpClusters;
use App\Support\Geo;
use App\Support\Hid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Recorridos grabados para descubrir topes nuevos: la web pide a una Telpo que grabe, la Telpo manda
 * su traza GPS y los golpes que sintio, y aqui se revisan los candidatos y se vuelven topes.
 */
class BumpRecordingController extends Controller
{
    /** Un tope nuevo a menos de esto (m) de uno existente, en el mismo sentido, se considera repetido. */
    private const DUPLICATE_RADIUS_M = 12.0;

    public function index(): JsonResponse
    {
        $items = BumpRecording::query()
            ->with('device:id,unit_number,label')
            ->withCount(['points', 'hits'])
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (BumpRecording $r) => $this->summary($r));

        $devices = Device::query()->where('status', 'active')->orderBy('unit_number')->orderBy('id')
            ->get(['id', 'unit_number', 'label', 'last_seen_at'])
            ->map(fn (Device $d) => [
                'id' => $d->getRouteKey(),
                'unit_number' => $d->unit_number,
                'label' => $d->label,
                'online' => $d->isOnline(),
            ])->values();

        return response()->json(['data' => $items, 'devices' => $devices]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:40'],
            'minutes' => ['nullable', 'integer', 'between:10,480'],
            'name' => ['nullable', 'string', 'max:80'],
        ]);

        $deviceId = Hid::decode(Device::HASH_SCOPE, $data['device_id']);
        $device = $deviceId === null ? null : Device::query()->where('status', 'active')->find($deviceId);
        if ($device === null) {
            return response()->json(['message' => 'Equipo no encontrado.'], 422);
        }

        // Una sola grabacion activa por equipo.
        $running = BumpRecording::query()->where('device_id', $device->id)
            ->where('status', BumpRecording::ACTIVE)->where('ends_at', '>', now())->exists();
        if ($running) {
            return response()->json(['message' => 'Ese equipo ya esta grabando. Detenla primero.'], 422);
        }

        $minutes = (int) ($data['minutes'] ?? 180);
        $rec = BumpRecording::create([
            'device_id' => $device->id,
            'name' => $data['name'] ?? null,
            'status' => BumpRecording::ACTIVE,
            'started_at' => now(),
            'ends_at' => now()->addMinutes($minutes),
            'created_by' => $request->user()->id,
        ]);

        AuditLog::record('bump_recording_started', $request->user()->id, $rec->getRouteKey(), ['unit' => $device->unit_number, 'minutes' => $minutes], $request->ip());

        return response()->json(['data' => $this->summary($rec->load('device:id,unit_number,label')->loadCount(['points', 'hits']))], 201);
    }

    public function stop(Request $request, BumpRecording $recording): JsonResponse
    {
        if ($recording->status === BumpRecording::ACTIVE) {
            $recording->update(['status' => BumpRecording::FINISHED, 'finished_at' => now(), 'ends_at' => now()]);
            AuditLog::record('bump_recording_stopped', $request->user()->id, $recording->getRouteKey(), [], $request->ip());
        }

        return response()->json(['data' => $this->summary($recording->load('device:id,unit_number,label')->loadCount(['points', 'hits']))]);
    }

    public function destroy(Request $request, BumpRecording $recording): JsonResponse
    {
        $key = $recording->getRouteKey();
        $recording->delete();
        AuditLog::record('bump_recording_deleted', $request->user()->id, $key, [], $request->ip());

        return response()->json(['ok' => true]);
    }

    /** Traza, golpes y topes candidatos de un recorrido. */
    public function show(Request $request, BumpRecording $recording): JsonResponse
    {
        $minP2p = (float) $request->query('min_p2p', 4.0);
        $minP2p = max(0.0, min(100.0, $minP2p));

        $recording->load('device:id,unit_number,label')->loadCount(['points', 'hits']);

        // Traza compacta: [lat, lng, km/h, hora]. Un recorrido de 3 h son unos miles de puntos.
        $points = $recording->points()->orderBy('t_ms')
            ->get(['latitude', 'longitude', 'speed_mps', 't_ms'])
            ->map(fn ($p) => [round($p->latitude, 6), round($p->longitude, 6), $p->speed_mps === null ? null : (int) round($p->speed_mps * 3.6), (int) $p->t_ms])
            ->all();

        $hitRows = $recording->hits()->orderBy('t_ms')->get();
        $hits = $hitRows->map(fn ($h) => [
            'id' => (int) $h->id,
            't_ms' => (int) $h->t_ms,
            'lat' => (float) $h->latitude,
            'lng' => (float) $h->longitude,
            'bearing' => $h->bearing,
            'speed_kmh' => $h->speed_kmh,
            'p2p' => round((float) $h->p2p, 1),
            'status' => $h->status,
            'source' => $h->source,
        ])->all();

        // Los descartados no vuelven a proponerse; los que no pasan el umbral solo se dibujan en la grafica.
        // Los marcados a mano no tienen fuerza medida: el minimo no los filtra.
        $forClusters = array_values(array_filter($hits, fn ($h) => ($h['source'] === 'manual' || $h['p2p'] >= $minP2p) && $h['status'] !== 'discarded'));

        return response()->json([
            'data' => $this->summary($recording),
            'points' => $points,
            'hits' => $hits,
            'clusters' => BumpClusters::build($forClusters),
            'min_p2p' => $minP2p,
        ]);
    }

    /** Convierte un grupo de golpes en un tope oficial (con el sentido del recorrido). */
    public function accept(Request $request, BumpRecording $recording): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'hit_ids' => ['required', 'array', 'min:1', 'max:200'],
            'hit_ids.*' => ['integer'],
            'both_directions' => ['nullable', 'boolean'],
            'radius_m' => ['nullable', 'integer', 'between:20,500'],
            'force' => ['nullable', 'boolean'],
        ]);

        $hits = $recording->hits()->whereIn('id', $data['hit_ids'])->get();
        if ($hits->isEmpty()) {
            return response()->json(['message' => 'Esos golpes no pertenecen a este recorrido.'], 422);
        }

        $rows = $hits->map(fn ($h) => ['lat' => (float) $h->latitude, 'lng' => (float) $h->longitude, 'bearing' => $h->bearing])->all();
        [$lat, $lng] = BumpClusters::centroid($rows);
        $heading = ($data['both_directions'] ?? false) ? null : BumpClusters::meanBearing($rows);

        if (! ($data['force'] ?? false)) {
            $similar = $this->similarTo($lat, $lng, $heading);
            if ($similar !== null) {
                return response()->json([
                    'message' => "Ya existe «{$similar['name']}» a {$similar['distance_m']} m en ese sentido. Si es otro tope, confirma para guardarlo igual.",
                    'similar' => $similar,
                ], 409);
            }
        }

        $bump = DB::transaction(function () use ($data, $hits, $lat, $lng, $heading, $recording) {
            $bump = SpeedBump::create([
                'name' => $data['name'],
                'latitude' => round($lat, 6),
                'longitude' => round($lng, 6),
                'radius_m' => $data['radius_m'] ?? null,
                'heading_deg' => $heading,
                'active' => true,
                'notes' => 'Grabado '.$recording->started_at->format('Y-m-d').' ('.$hits->count().' golpe(s))',
            ]);
            DB::table('bump_recording_hits')->whereIn('id', $hits->pluck('id'))
                ->update(['status' => 'accepted', 'speed_bump_id' => $bump->id]);

            return $bump;
        });

        AuditLog::record('bump_created', $request->user()->id, $bump->getRouteKey(), ['name' => $bump->name, 'from_recording' => $recording->getRouteKey()], $request->ip());

        return response()->json(['data' => ['id' => $bump->getRouteKey(), 'name' => $bump->name, 'heading_deg' => $bump->heading_deg]], 201);
    }

    /** Marca golpes como falsos: ya no se vuelven a proponer. */
    public function discard(Request $request, BumpRecording $recording): JsonResponse
    {
        $data = $request->validate([
            'hit_ids' => ['required', 'array', 'min:1', 'max:200'],
            'hit_ids.*' => ['integer'],
        ]);

        $count = $recording->hits()->whereIn('id', $data['hit_ids'])->where('status', 'new')->update(['status' => 'discarded']);

        return response()->json(['discarded' => $count]);
    }

    /** @return array{name:string,distance_m:int}|null */
    private function similarTo(float $lat, float $lng, ?int $heading): ?array
    {
        // Un grado de latitud son ~111 km: se acota la consulta a ~0.001 grados (~110 m).
        $near = SpeedBump::query()
            ->whereBetween('latitude', [$lat - 0.001, $lat + 0.001])
            ->whereBetween('longitude', [$lng - 0.001, $lng + 0.001])
            ->get(['name', 'latitude', 'longitude', 'heading_deg']);

        foreach ($near as $b) {
            $d = Geo::distanceM($lat, $lng, $b->latitude, $b->longitude);
            if ($d > self::DUPLICATE_RADIUS_M) {
                continue;
            }
            // Mismo sentido si alguno vale "ambos" o los rumbos son parecidos.
            $sameWay = $heading === null || $b->heading_deg === null
                || BumpClusters::angleDiff($heading, $b->heading_deg) <= 60.0;
            if ($sameWay) {
                return ['name' => $b->name, 'distance_m' => (int) round($d)];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function summary(BumpRecording $r): array
    {
        return [
            'id' => $r->getRouteKey(),
            'name' => $r->name,
            'unit_number' => $r->device?->unit_number,
            'device_label' => $r->device?->label,
            'status' => $r->isRunning() ? 'active' : 'finished',
            'started_at' => $r->started_at?->toIso8601String(),
            'ends_at' => $r->ends_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
            'points_count' => (int) ($r->points_count ?? 0),
            'hits_count' => (int) ($r->hits_count ?? 0),
            'diag' => $r->diag ? json_decode($r->diag, true) : null,
            'diag_at' => $r->diag ? $r->updated_at?->toIso8601String() : null,
        ];
    }
}

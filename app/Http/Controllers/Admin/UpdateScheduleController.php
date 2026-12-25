<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\DispatchUpdateSchedules;
use App\Http\Controllers\Controller;
use App\Models\AppUpdate;
use App\Models\AuditLog;
use App\Models\UpdateSchedule;
use App\Support\Hid;
use App\Support\UpdateWorkers;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** Actualizaciones programadas: elegir hora, ver y cancelar. */
class UpdateScheduleController extends Controller
{
    public function index(): JsonResponse
    {
        $rows = UpdateSchedule::query()
            ->with('appUpdate:id,version_name,version_code')
            ->orderByRaw("(CASE WHEN status IN ('pending','running') THEN 0 ELSE 1 END)")
            ->orderByDesc('run_at')
            ->limit(30)
            ->get();

        // Red de seguridad: si hay programaciones abiertas y ningun vigilante vivo, se lanza uno.
        $this->ensureWaiter($rows->contains(fn (UpdateSchedule $s) => in_array($s->status, [UpdateSchedule::PENDING, UpdateSchedule::RUNNING], true)));

        return response()->json([
            'data' => $rows->map(fn (UpdateSchedule $s) => [
                'id' => $s->getRouteKey(),
                'update_id' => $s->appUpdate?->getRouteKey(),
                'version_name' => $s->appUpdate?->version_name,
                'version_code' => $s->appUpdate?->version_code,
                'run_at' => $s->run_at?->toIso8601String(),
                'scope' => $s->scope,
                'retry_every_min' => $s->retry_every_min,
                'retry_until' => $s->retry_until?->toIso8601String(),
                'status' => $s->status,
                'queued_total' => $s->queued_total,
                'note' => $s->note,
            ])->values(),
            'waiter_alive' => $this->waiterAlive(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'update_id' => ['required', 'string', 'max:40'],
            'run_at' => ['required', 'date'],
            'scope' => ['required', Rule::in(['all', 'missing'])],
            'retry_every_min' => ['nullable', 'integer', 'min:0', 'max:240'],
            'retry_hours' => ['nullable', 'integer', 'min:0', 'max:48'],
        ]);

        $updateId = Hid::decode(AppUpdate::HASH_SCOPE, $data['update_id']);
        $update = $updateId === null ? null : AppUpdate::find($updateId);
        if ($update === null) {
            return response()->json(['message' => 'La versión elegida no existe.'], 422);
        }

        $runAt = CarbonImmutable::parse($data['run_at'])->utc();
        if ($runAt->lt(now()->subMinute())) {
            return response()->json(['message' => 'La hora ya pasó. Elige una hora futura.'], 422);
        }
        if ($runAt->gt(now()->addDays(60))) {
            return response()->json(['message' => 'Programa a menos de 60 días.'], 422);
        }

        $every = (int) ($data['retry_every_min'] ?? 0);
        $hours = (int) ($data['retry_hours'] ?? 0);
        $retries = $every > 0 && $hours > 0;

        $schedule = UpdateSchedule::create([
            'app_update_id' => $update->id,
            'run_at' => $runAt,
            'scope' => $data['scope'],
            'retry_every_min' => $retries ? $every : 0,
            'retry_until' => $retries ? $runAt->addHours($hours) : null,
            'status' => UpdateSchedule::PENDING,
            'created_by' => $request->user()->id,
        ]);
        AuditLog::record('app_update_scheduled', $request->user()->id, $update->getRouteKey(), [
            'run_at' => $runAt->toIso8601String(), 'scope' => $schedule->scope, 'version' => $update->version_name,
        ], $request->ip());

        $this->ensureWaiter(true, force: true);

        return response()->json(['id' => $schedule->getRouteKey()], 201);
    }

    /** Cancela una programacion que aun no se suelta (las instalaciones ya en cola se cancelan en su lista). */
    public function cancel(Request $request, UpdateSchedule $schedule): JsonResponse
    {
        $changed = UpdateSchedule::where('id', $schedule->id)
            ->whereIn('status', [UpdateSchedule::PENDING, UpdateSchedule::RUNNING])
            ->update(['status' => UpdateSchedule::CANCELLED, 'note' => 'Cancelada por el administrador.', 'updated_at' => now()]);
        if ($changed > 0) {
            AuditLog::record('app_update_schedule_cancelled', $request->user()->id, $schedule->getRouteKey(), [], $request->ip());
        }

        return response()->json(['cancelled' => $changed > 0]);
    }

    private function waiterAlive(): bool
    {
        $beat = Cache::get(DispatchUpdateSchedules::HEARTBEAT_KEY);

        return is_int($beat) && time() - $beat < 60;
    }

    private function ensureWaiter(bool $needed, bool $force = false): void
    {
        if (! $needed || (! $force && $this->waiterAlive())) {
            return;
        }
        // Evita lanzar varios vigilantes si se consulta la lista seguido.
        if (! Cache::add('telpo.schedule.waiter.spawn', 1, 20)) {
            return;
        }
        UpdateWorkers::spawnScheduleWaiter();
    }
}

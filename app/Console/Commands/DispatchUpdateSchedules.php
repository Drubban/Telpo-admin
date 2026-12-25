<?php

namespace App\Console\Commands;

use App\Models\AppUpdateRun;
use App\Models\UpdateSchedule;
use App\Services\UpdateQueue;
use App\Support\Adb;
use App\Support\UpdateWorkers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Suelta las actualizaciones programadas cuando llega su hora y reintenta a las unidades que no
 * respondieron. Dos formas de correr, las dos seguras a la vez (el reclamo de cada programacion es atomico):
 *   - Programador de Laravel cada minuto (routes/console.php): php artisan schedule:run
 *   - Vigilante en segundo plano (--wait): lo lanza la web al programar y se cierra solo al terminar.
 */
class DispatchUpdateSchedules extends Command
{
    public const HEARTBEAT_KEY = 'telpo.schedule.waiter';

    protected $signature = 'telpo:dispatch-schedules {--wait : Se queda esperando hasta que no haya programaciones activas}';

    protected $description = 'Pone en cola las actualizaciones programadas que ya llegaron a su hora';

    public function handle(UpdateQueue $queue): int
    {
        if (! $this->option('wait')) {
            $this->tick($queue);

            return self::SUCCESS;
        }

        // Si ya hay otro vigilante vivo, este no hace falta.
        $beat = Cache::get(self::HEARTBEAT_KEY);
        if (is_int($beat) && time() - $beat < 45) {
            return self::SUCCESS;
        }

        while (true) {
            Cache::put(self::HEARTBEAT_KEY, time(), 120);
            $this->tick($queue);

            $open = UpdateSchedule::whereIn('status', [UpdateSchedule::PENDING, UpdateSchedule::RUNNING])->exists();
            if (! $open) {
                break;
            }
            sleep(20);
        }
        Cache::forget(self::HEARTBEAT_KEY);

        return self::SUCCESS;
    }

    private function tick(UpdateQueue $queue): void
    {
        try {
            $this->dispatchDue($queue);
            $this->retryUnreachable($queue);
        } catch (\Throwable $e) {
            report($e);
            $this->error('Error al despachar: '.$e->getMessage());
        }
    }

    /** Programaciones pendientes cuya hora ya llego. */
    private function dispatchDue(UpdateQueue $queue): void
    {
        $due = UpdateSchedule::where('status', UpdateSchedule::PENDING)->where('run_at', '<=', now())->orderBy('run_at')->get();

        foreach ($due as $schedule) {
            // Reclamo atomico: si otro proceso ya la tomo, esta actualizacion cuenta 0 filas y se omite.
            $claimed = UpdateSchedule::where('id', $schedule->id)
                ->where('status', UpdateSchedule::PENDING)
                ->update(['status' => UpdateSchedule::RUNNING, 'last_dispatch_at' => now(), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }

            $update = $schedule->appUpdate;
            if ($update === null || ! is_file($update->absolutePath())) {
                $this->finish($schedule, 'El APK ya no está en el servidor.');
                continue;
            }
            if (Adb::version() === null) {
                $this->finish($schedule, 'adb no está disponible en el servidor ('.Adb::binary().').');
                continue;
            }

            $result = $queue->enqueue($update, $schedule->scope);
            $schedule->queued_total += $result['queued'];
            $schedule->note = "Soltada: {$result['queued']} en cola, {$result['without_ip']} sin IP.";
            $schedule->save();
            if ($result['queued'] > 0) {
                UpdateWorkers::spawn($update->id, $result['queued']);
            }
            $this->info("Programacion {$schedule->id}: {$result['queued']} en cola.");

            if ($schedule->retry_every_min <= 0 || $schedule->retry_until === null) {
                $this->finishWhenIdle($schedule);
            }
        }
    }

    /** Reintentos: vuelve a encolar las unidades cuyo ultimo intento fue "sin conexion". */
    private function retryUnreachable(UpdateQueue $queue): void
    {
        $open = UpdateSchedule::where('status', UpdateSchedule::RUNNING)->get();

        foreach ($open as $schedule) {
            $update = $schedule->appUpdate;
            if ($update === null) {
                $this->finish($schedule, 'La actualización ya no existe.');
                continue;
            }

            $retries = $schedule->retry_every_min > 0 && $schedule->retry_until !== null;
            if (! $retries) {
                $this->finishWhenIdle($schedule);
                continue;
            }
            if (now()->gte($schedule->retry_until)) {
                $this->finish($schedule, 'Terminó la ventana de reintentos.');
                continue;
            }

            $last = $schedule->last_dispatch_at;
            if ($last !== null && $last->copy()->addMinutes($schedule->retry_every_min)->gt(now())) {
                continue;
            }
            // Reintenta solo cuando ya no hay instalaciones en curso de esta actualizacion.
            if ($update->runs()->whereIn('status', AppUpdateRun::ACTIVE)->exists()) {
                continue;
            }

            $claimed = UpdateSchedule::where('id', $schedule->id)
                ->where('status', UpdateSchedule::RUNNING)
                ->where(fn ($q) => $last === null ? $q->whereNull('last_dispatch_at') : $q->where('last_dispatch_at', $last))
                ->update(['last_dispatch_at' => now(), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }

            $result = $queue->enqueue($update, 'unreachable');
            if ($result['queued'] === 0) {
                $this->finish($schedule, 'Todas las unidades quedaron atendidas.');
                continue;
            }
            $schedule->queued_total += $result['queued'];
            $schedule->note = "Reintento: {$result['queued']} unidades sin conexión en cola.";
            $schedule->save();
            UpdateWorkers::spawn($update->id, $result['queued']);
        }
    }

    private function finishWhenIdle(UpdateSchedule $schedule): void
    {
        $busy = $schedule->appUpdate?->runs()->whereIn('status', AppUpdateRun::ACTIVE)->exists() ?? false;
        if (! $busy) {
            $this->finish($schedule, $schedule->note);
        }
    }

    private function finish(UpdateSchedule $schedule, ?string $note): void
    {
        $schedule->status = UpdateSchedule::FINISHED;
        $schedule->note = $note;
        $schedule->save();
    }
}

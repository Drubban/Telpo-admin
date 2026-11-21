<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\DeviceEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneTelpoData extends Command
{
    protected $signature = 'telpo:prune {--days= : Dias de historial que se conservan (por defecto TELPO_RETENTION_DAYS; 0 = nunca)}';

    protected $description = 'Limpieza opcional de eventos y bitacora antiguos. Por defecto no borra nada';

    public function handle(): int
    {
        // Eventos, bitacora y pasos por topes (bump_passes) sirven para reconstruir incidentes: por
        // defecto NO se borran. Solo se limpian si se define TELPO_RETENTION_DAYS (> 0) o --days.
        $days = $this->option('days') !== null ? (int) $this->option('days') : (int) config('telpo.retention_days');

        $events = 0;
        $audit = 0;
        if ($days > 0) {
            $limit = now()->subDays(max(30, $days));
            $events = DeviceEvent::where('occurred_at', '<', $limit)->delete();
            $audit = AuditLog::where('created_at', '<', $limit)->delete();
        }

        // Historial del semaforo de red: solo sirve para diagnostico reciente.
        $signal = DB::table('device_signal_samples')
            ->where('sampled_at', '<', now()->subDays(\App\Support\Signal::RETENTION_DAYS))->delete();

        $this->info($days > 0
            ? "Eventos borrados: {$events}. Bitacora borrada: {$audit}. Muestras de señal borradas: {$signal}."
            : "Eventos y bitacora conservados (sin limite). Muestras de señal borradas: {$signal}.");

        return self::SUCCESS;
    }
}

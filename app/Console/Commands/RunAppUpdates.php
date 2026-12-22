<?php

namespace App\Console\Commands;

use App\Models\AppUpdateRun;
use App\Services\AppUpdateInstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Trabajador de instalaciones: toma intentos "pending" de uno en uno y los ejecuta por adb. La web
 * lanza varios en paralelo; cada uno reserva su intento con bloqueo para que no se repitan.
 * Tambien se puede correr a mano: php artisan telpo:run-updates
 */
class RunAppUpdates extends Command
{
    protected $signature = 'telpo:run-updates {update? : ID numerico de la actualizacion (vacio = todas las pendientes)}';

    protected $description = 'Instala por adb las actualizaciones del kiosko que estan en cola';

    public function handle(AppUpdateInstaller $installer): int
    {
        $updateId = $this->argument('update') !== null ? (int) $this->argument('update') : null;
        $done = 0;

        while (($run = $this->claim($updateId)) !== null) {
            try {
                $installer->run($run);
            } catch (\Throwable $e) {
                report($e);
                $run->status = AppUpdateRun::FAILED;
                $run->message = 'Error inesperado: '.mb_substr($e->getMessage(), 0, 300);
                $run->finished_at = now();
                $run->save();
            }
            $done++;
        }

        $this->info("Instalaciones procesadas: {$done}.");

        return self::SUCCESS;
    }

    /** Reserva el siguiente intento pendiente (SKIP LOCKED evita que dos trabajadores tomen el mismo). */
    private function claim(?int $updateId): ?AppUpdateRun
    {
        return DB::transaction(function () use ($updateId) {
            $query = AppUpdateRun::where('status', AppUpdateRun::PENDING)->orderBy('id');
            if ($updateId !== null) {
                $query->where('app_update_id', $updateId);
            }
            $run = $query->lock('for update skip locked')->first();
            if ($run === null) {
                return null;
            }
            $run->status = AppUpdateRun::RUNNING;
            $run->started_at = now();
            $run->save();

            return $run;
        });
    }
}

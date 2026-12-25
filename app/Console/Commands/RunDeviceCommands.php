<?php

namespace App\Console\Commands;

use App\Models\DeviceCommand;
use App\Services\DeviceCommandRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Trabajador de ordenes remotas: toma las "pending" una por una y las ejecuta por adb. */
class RunDeviceCommands extends Command
{
    protected $signature = 'telpo:run-commands';

    protected $description = 'Ejecuta por adb las ordenes remotas en cola (estado, reiniciar, apagar...)';

    public function handle(DeviceCommandRunner $runner): int
    {
        $done = 0;
        while (($command = $this->claim()) !== null) {
            try {
                $runner->run($command);
            } catch (\Throwable $e) {
                report($e);
                $command->status = DeviceCommand::FAILED;
                $command->message = 'Error inesperado: '.mb_substr($e->getMessage(), 0, 300);
                $command->finished_at = now();
                $command->save();
            }
            $done++;
        }
        $this->info("Ordenes procesadas: {$done}.");

        return self::SUCCESS;
    }

    private function claim(): ?DeviceCommand
    {
        return DB::transaction(function () {
            $command = DeviceCommand::where('status', DeviceCommand::PENDING)->orderBy('id')->lock('for update skip locked')->first();
            if ($command === null) {
                return null;
            }
            $command->status = DeviceCommand::RUNNING;
            $command->started_at = now();
            $command->save();

            return $command;
        });
    }
}

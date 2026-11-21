<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceMergeService;
use Illuminate\Console\Command;

class MergeDuplicateDevices extends Command
{
    protected $signature = 'telpo:merge-duplicates {--apply : Aplica la fusion (sin esto solo muestra lo que haria)}
        {--by-unit : Tambien une registros con la misma unidad (ignora mayusculas, espacios y guiones)}';

    protected $description = 'Une los registros duplicados del mismo equipo (por ejemplo, tras reinstalar la app)';

    public function handle(DeviceMergeService $merger): int
    {
        $devices = Device::withTrashed()->orderByDesc('last_seen_at')->get();
        $pairs = [];

        // 1) Mismo numero de serie = mismo aparato.
        foreach ($devices->filter(fn (Device $d) => $d->serial)->groupBy('serial') as $group) {
            $this->collect($group, $pairs);
        }

        // 2) Misma unidad: solo si no se contradicen los IMEI (dos IMEI distintos son aparatos distintos).
        if ($this->option('by-unit')) {
            $byUnit = $devices->filter(fn (Device $d) => $d->unit_number)
                ->groupBy(fn (Device $d) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($d->unit_number)));
            foreach ($byUnit as $group) {
                $this->collect($group, $pairs);
            }
        }

        if ($pairs === []) {
            $this->info('No se encontraron duplicados.');

            return self::SUCCESS;
        }

        foreach ($pairs as [$keep, $old]) {
            $this->line(sprintf(
                '%s  conserva [%s | IMEI %s | visto %s]  <-  une [%s | IMEI %s | visto %s]',
                $this->option('apply') ? 'UNIENDO' : 'Se uniria',
                $keep->unit_number ?? '—', $keep->imei ?? 'sin IMEI', $keep->last_seen_at?->diffForHumans() ?? 'nunca',
                $old->unit_number ?? '—', $old->imei ?? 'sin IMEI', $old->last_seen_at?->diffForHumans() ?? 'nunca',
            ));
            if ($this->option('apply')) {
                $merger->merge($keep->fresh() ?? $keep, $old->fresh() ?? $old);
            }
        }

        if (! $this->option('apply')) {
            $this->warn('Es una simulacion. Agrega --apply para aplicar.');
        }

        return self::SUCCESS;
    }

    /**
     * Toma el mas reciente como el que se conserva y propone unir los demas a el.
     *
     * @param  \Illuminate\Support\Collection<int, Device>  $group
     * @param  array<int, array{0: Device, 1: Device}>  $pairs
     */
    private function collect($group, array &$pairs): void
    {
        if ($group->count() < 2) {
            return;
        }
        $keep = $group->reject->trashed()->first() ?? $group->first();
        foreach ($group as $other) {
            if ($other->is($keep) || ($keep->imei && $other->imei && $keep->imei !== $other->imei)) {
                continue;
            }
            // Un registro nunca se une dos veces.
            foreach ($pairs as [, $already]) {
                if ($already->is($other)) {
                    continue 2;
                }
            }
            $pairs[] = [$keep, $other];
        }
    }
}

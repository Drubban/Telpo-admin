<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Device;
use Illuminate\Support\Facades\DB;

/**
 * Une dos registros del MISMO equipo fisico (por ejemplo, tras reinstalar la app queda un registro
 * nuevo sin IMEI y el anterior con todo el historial). El registro que se conserva ($keep) es el
 * que tiene el token vigente; del anterior ($old) se pasa todo el historial y los datos que falten.
 */
class DeviceMergeService
{
    /** Tablas con historial por equipo y las columnas que forman su llave unica (para no chocar). */
    private const CHILDREN = [
        'device_events' => null,
        'bump_passes' => null,
        'data_usage_daily' => ['period_start', 'day'],
        'usage_alerts' => ['period_start', 'threshold'],
        'device_signal_samples' => ['sampled_at'],
    ];

    /** Campos que, si faltan en $keep, se heredan de $old. */
    private const INHERIT = ['unit_number', 'label', 'serial', 'model', 'phone_number', 'phone_source', 'sim_iccid'];

    public function merge(Device $keep, Device $old, ?int $userId = null, ?string $ip = null): void
    {
        if ($keep->is($old)) {
            return;
        }

        DB::transaction(function () use ($keep, $old, $userId, $ip) {
            foreach (self::CHILDREN as $table => $uniqueCols) {
                $this->moveRows($table, $uniqueCols, $keep->id, $old->id);
            }

            // Primero se libera el IMEI del registro viejo (es unico) y luego lo toma el vigente.
            $imei = $old->imei;
            if ($imei !== null) {
                $old->imei = null;
                $old->saveQuietly();
                if ($keep->imei === null) {
                    $keep->imei = $imei;
                }
            }

            foreach (self::INHERIT as $field) {
                if (($keep->{$field} === null || $keep->{$field} === '') && ! empty($old->{$field})) {
                    $keep->{$field} = $old->{$field};
                    if ($field === 'unit_number') {
                        $keep->unit_updated_at = $old->unit_updated_at ?? now();
                    }
                }
            }
            $keep->save();

            AuditLog::record('device_merged', $userId, $keep->getRouteKey(), [
                'merged_unit' => $old->unit_number,
                'merged_imei' => $imei,
            ], $ip);

            // Ya no queda historial en el viejo: se borra de verdad para liberar install_id y token.
            $old->forceDelete();
        });
    }

    /** @param list<string>|null $uniqueCols */
    private function moveRows(string $table, ?array $uniqueCols, int $keepId, int $oldId): void
    {
        if ($uniqueCols === null) {
            DB::table($table)->where('device_id', $oldId)->update(['device_id' => $keepId]);

            return;
        }

        // Se pasan solo las filas que no chocan con una del vigente; las repetidas se descartan.
        $same = implode(' AND ', array_map(fn ($c) => "k.{$c} = t.{$c}", $uniqueCols));
        DB::statement(
            "UPDATE {$table} AS t SET device_id = ? WHERE t.device_id = ? "
            ."AND NOT EXISTS (SELECT 1 FROM {$table} AS k WHERE k.device_id = ? AND {$same})",
            [$keepId, $oldId, $keepId]
        );
        DB::table($table)->where('device_id', $oldId)->delete();
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Eliminar" un equipo lo oculta pero conserva todo su historial (eventos, consumo, topes).
        Schema::table('devices', function (Blueprint $table) {
            $table->softDeletes();
        });

        // Registro permanente de cada vez que una unidad paso por un tope, con la velocidad al pasar.
        // No se borra con la limpieza automatica. unit_number/bump_* son copia del momento: sirven
        // aunque despues se renombre la unidad o se elimine el tope.
        Schema::create('bump_passes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // lo genera la Telpo; vuelve idempotente el reenvio
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('unit_number', 40)->nullable();
            $table->unsignedBigInteger('speed_bump_id')->nullable(); // sin FK: el historial sobrevive al tope
            $table->string('bump_name', 80)->nullable();
            $table->double('bump_latitude')->nullable();
            $table->double('bump_longitude')->nullable();
            $table->timestamp('passed_at');
            $table->date('local_day'); // dia en hora local; sirve para numerar "vez N del dia"
            $table->unsignedSmallInteger('speed_kmh')->nullable();
            $table->unsignedSmallInteger('approach_kmh')->nullable(); // velocidad cuando sono el aviso
            $table->unsignedSmallInteger('min_distance_m')->nullable();
            $table->timestamp('received_at');

            $table->index(['device_id', 'passed_at']);
            $table->index(['speed_bump_id', 'passed_at']);
            $table->index('local_day');
        });

        // Rescata el historial de avisos de tope que ya estaba en device_events (solo PostgreSQL).
        // Esa velocidad es la del AVISO (antes del tope), por eso va en approach_kmh y no en speed_kmh.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                INSERT INTO bump_passes (uuid, device_id, unit_number, speed_bump_id, bump_name, bump_latitude, bump_longitude,
                                         passed_at, local_day, approach_kmh, min_distance_m, received_at)
                SELECT e.uuid, e.device_id, d.unit_number, sb.id,
                       LEFT(COALESCE(sb.name, e.detail ->> 'bump_name'), 80), sb.latitude, sb.longitude,
                       e.occurred_at, (e.occurred_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date,
                       CASE WHEN e.detail ->> 'speed_kmh' ~ '^[0-9]{1,3}$' THEN (e.detail ->> 'speed_kmh')::int END,
                       CASE WHEN e.detail ->> 'distance_m' ~ '^[0-9]{1,5}$' THEN (e.detail ->> 'distance_m')::int END,
                       e.received_at
                FROM device_events e
                JOIN devices d ON d.id = e.device_id
                LEFT JOIN speed_bumps sb ON sb.id = CASE WHEN e.detail ->> 'bump_id' ~ '^[0-9]{1,12}$' THEN (e.detail ->> 'bump_id')::bigint END
                WHERE e.type = 'bump_alert'
                ON CONFLICT (uuid) DO NOTHING
            SQL, [config('telpo.timezone', 'America/Mexico_City')]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bump_passes');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};

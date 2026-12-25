<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Volumen del aviso de tope por equipo (10-100). NULL = usa el valor general de la web.
        Schema::table('devices', function (Blueprint $table) {
            $table->unsignedTinyInteger('bump_volume')->nullable();
        });

        // Actualizaciones programadas: a la hora indicada el servidor las pone en cola para las unidades.
        Schema::create('update_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('app_update_id')->constrained('app_updates')->cascadeOnDelete();
            $table->timestamp('run_at')->index();
            // all = todas las unidades con IP; missing = solo las que aun no tienen esa version.
            $table->string('scope', 12)->default('missing');
            // Cada cuantos minutos se reintenta a las unidades sin conexion (0 = no reintentar).
            $table->unsignedSmallInteger('retry_every_min')->default(30);
            $table->timestamp('retry_until')->nullable();
            // pending, running, finished, cancelled
            $table->string('status', 12)->default('pending')->index();
            $table->timestamp('last_dispatch_at')->nullable();
            $table->unsignedInteger('queued_total')->default(0);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Ordenes remotas a una unidad (estado, reiniciar, apagar, modo avion...), ejecutadas por adb.
        Schema::create('device_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('action', 24);
            // pending, running, success, failed, unreachable, unauthorized
            $table->string('status', 16)->default('pending');
            $table->string('message', 500)->nullable();
            $table->json('result')->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'id']);
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_commands');
        Schema::dropIfExists('update_schedules');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('bump_volume');
        });
    }
};

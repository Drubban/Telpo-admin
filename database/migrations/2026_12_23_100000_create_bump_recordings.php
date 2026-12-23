<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Una grabacion = un recorrido hecho con una Telpo para descubrir topes nuevos.
        Schema::create('bump_recordings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('name', 80)->nullable();
            $table->string('status', 12)->default('active'); // active | finished
            $table->timestamp('started_at');
            $table->timestamp('ends_at'); // la app se detiene sola al llegar aqui
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'status']);
        });

        // Traza del GPS (un punto cada pocos segundos) para dibujar el recorrido.
        Schema::create('bump_recording_points', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recording_id')->constrained('bump_recordings')->cascadeOnDelete();
            $table->unsignedBigInteger('t_ms'); // hora del equipo en ms
            $table->double('latitude');
            $table->double('longitude');
            $table->float('speed_mps')->nullable();
            $table->unsignedSmallInteger('bearing')->nullable();
            $table->float('accuracy')->nullable();
            $table->unique(['recording_id', 't_ms']); // reenviar un lote no duplica nada
        });

        // Golpes verticales detectados con el acelerometro (candidatos a tope).
        Schema::create('bump_recording_hits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recording_id')->constrained('bump_recordings')->cascadeOnDelete();
            $table->unsignedBigInteger('t_ms');
            $table->double('latitude');
            $table->double('longitude');
            $table->unsignedSmallInteger('bearing')->nullable();
            $table->unsignedSmallInteger('speed_kmh')->nullable();
            $table->float('p2p'); // pico a pico vertical en m/s2
            $table->float('peak_up')->default(0);
            $table->float('peak_down')->default(0);
            $table->string('status', 10)->default('new'); // new | accepted | discarded
            $table->foreignId('speed_bump_id')->nullable()->constrained('speed_bumps')->nullOnDelete();
            $table->unique(['recording_id', 't_ms']);
            $table->index(['recording_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bump_recording_hits');
        Schema::dropIfExists('bump_recording_points');
        Schema::dropIfExists('bump_recordings');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ultima posicion de cada unidad (una fila por unidad, sin historial): solo se llena mientras
        // alguien la esta viendo en la pagina "Ubicacion en vivo".
        Schema::create('device_live_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained('devices')->cascadeOnDelete();
            $table->double('latitude')->nullable();
            $table->double('longitude')->nullable();
            $table->float('accuracy_m')->nullable();
            $table->float('speed_mps')->nullable();
            $table->unsignedSmallInteger('bearing')->nullable();
            // gps, net (red: antenas y Wi-Fi) o last (ultima posicion conocida del sistema)
            $table->string('provider', 8)->nullable();
            // ok o el motivo por el que no hay posicion: no_fix, no_permission, location_off
            $table->string('status', 16)->default('ok');
            $table->timestamp('fix_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
        });

        // "Quiero ver esta unidad": caduca sola si la pagina deja de renovarla.
        Schema::create('device_live_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained('devices')->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ends_at')->index();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamps();
        });

        // Actualizaciones programadas solo para unidades elegidas (hashes de equipo en JSON de ids numericos).
        Schema::table('update_schedules', function (Blueprint $table) {
            $table->json('device_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('update_schedules', function (Blueprint $table) {
            $table->dropColumn('device_ids');
        });
        Schema::dropIfExists('device_live_orders');
        Schema::dropIfExists('device_live_positions');
    }
};

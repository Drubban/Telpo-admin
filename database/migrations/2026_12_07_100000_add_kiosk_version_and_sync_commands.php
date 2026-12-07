<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            // Codigo de version (versionCode) del kiosko instalado: con el se compara contra la version objetivo.
            $table->unsignedInteger('app_version_code')->nullable();
            // Ultima orden de "Sincronizar ahora" (contador global) que este equipo ya atendio.
            $table->unsignedInteger('sync_seq_acked')->default(0);
            // Por que la Telpo pudo o no leer el numero/ICCID de la SIM (ok, hidden, sim_absent, ...).
            $table->string('sim_read_status', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['app_version_code', 'sync_seq_acked', 'sim_read_status']);
        });
    }
};

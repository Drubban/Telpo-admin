<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // De donde sale el golpe: el acelerometro ('sensor') o el boton TOPE de la app ('manual').
        Schema::table('bump_recording_hits', function (Blueprint $table) {
            $table->string('source', 8)->default('sensor')->after('peak_down');
        });
    }

    public function down(): void
    {
        Schema::table('bump_recording_hits', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
};

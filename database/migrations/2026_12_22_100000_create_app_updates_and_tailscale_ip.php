<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            // IP de Tailscale (100.64.0.0/10) por la que el servidor puede llegar al equipo por adb.
            $table->string('tailscale_ip', 45)->nullable()->index();
            // De donde salio: app (la Telpo la reporta), csv (importada de Tailscale) o manual.
            $table->string('tailscale_ip_source', 12)->nullable();
            $table->timestamp('tailscale_ip_at')->nullable();
        });

        // APK del kiosko subidos desde la web para instalarlos en las unidades.
        Schema::create('app_updates', function (Blueprint $table) {
            $table->id();
            $table->string('version_name', 40);
            $table->unsignedInteger('version_code')->nullable();
            $table->string('notes', 500)->nullable();
            $table->string('filename', 160);
            $table->string('path', 255);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64)->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        // Una fila por intento de instalacion de una actualizacion en un equipo.
        Schema::create('app_update_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('app_update_id')->constrained('app_updates')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('ip', 45);
            // pending, running, success, failed, unreachable, unauthorized, cancelled
            $table->string('status', 16)->default('pending');
            $table->text('message')->nullable();
            $table->string('installed_version_name', 40)->nullable();
            $table->unsignedInteger('installed_version_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['app_update_id', 'status']);
            $table->index(['app_update_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_update_runs');
        Schema::dropIfExists('app_updates');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn(['tailscale_ip', 'tailscale_ip_source', 'tailscale_ip_at']);
        });
    }
};

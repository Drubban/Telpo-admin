<?php

use App\Http\Controllers\Device\EnrollController;
use App\Http\Controllers\Device\LiveLocationController;
use App\Http\Controllers\Device\PulseController;
use App\Http\Controllers\Device\RecordingController;
use App\Http\Controllers\Device\SyncController;
use App\Http\Controllers\Device\UnitQrController;
use App\Http\Controllers\Widget\SummaryController;
use Illuminate\Support\Facades\Route;

// API para las Telpo (la usa la app Android). El prefijo /api lo agrega Laravel.
Route::prefix('v1/device')->group(function () {
    Route::post('enroll', EnrollController::class)->middleware('throttle:device-enroll');
    Route::post('sync', SyncController::class)->middleware(['throttle:device-sync', 'device']);
    // Pulso ligero cada ~2 min: marca al equipo conectado y avisa si hay "Sincronizar ahora" pendiente.
    Route::post('pulse', PulseController::class)->middleware(['throttle:device-pulse', 'device']);
    // Lotes de un recorrido grabado (traza GPS y golpes del acelerometro). Solo mientras se graba.
    // Codigo QR de la unidad (lo consulta a lusa-gestion el servidor; se pide al abrir esa pantalla de la app).
    Route::post('unit-qr', UnitQrController::class)->middleware(['throttle:device-unit-qr', 'device']);
    // Posicion en vivo (cada ~5 s, solo mientras la web la pide para esa unidad).
    Route::post('live', LiveLocationController::class)->middleware(['throttle:device-live', 'device']);
    Route::post('recording', RecordingController::class)->middleware(['throttle:device-sync', 'device']);
});

// Resumen de solo lectura para widgets de escritorio (Rainmeter / Lumen). Apagado si no hay
// TELPO_WIDGET_TOKEN en .env. Clave por Bearer o ?token=.
Route::get('v1/widget/summary', SummaryController::class)->middleware(['throttle:widget', 'widget']);

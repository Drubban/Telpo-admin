<?php

use App\Enums\CredentialKind;
use App\Http\Controllers\Admin\AppUpdateController;
use App\Http\Controllers\Admin\AppUpdateRunController;
use App\Http\Controllers\Admin\AppVersionController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BumpPassController;
use App\Http\Controllers\Admin\BumpRecordingController;
use App\Http\Controllers\Admin\BumpVolumeController;
use App\Http\Controllers\Admin\BumpRouteController;
use App\Http\Controllers\Admin\CredentialController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DeviceBumpPassController;
use App\Http\Controllers\Admin\DeviceController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\ExportController;
use App\Http\Controllers\Admin\KioskVersionController;
use App\Http\Controllers\Admin\LiveLocationController;
use App\Http\Controllers\Admin\MapConfigController;
use App\Http\Controllers\Admin\RemoteControlController;
use App\Http\Controllers\Admin\SpeedBumpController;
use App\Http\Controllers\Admin\SyncNowController;
use App\Http\Controllers\Admin\TailscaleImportController;
use App\Http\Controllers\Admin\TempCodeController;
use App\Http\Controllers\Admin\UpdateScheduleController;
use App\Http\Controllers\Admin\UpdateTargetController;
use App\Http\Controllers\Admin\UsageAlertController;
use App\Http\Controllers\Admin\UsageController;
use Illuminate\Support\Facades\Route;

// API del panel (sesion + CSRF). Los ids de equipos y eventos viajan hasheados.
Route::prefix('api/admin')->group(function () {
    Route::post('login', [AuthController::class, 'login']);

    Route::middleware(['auth', 'throttle:admin'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);

        Route::get('dashboard', DashboardController::class);

        Route::get('devices', [DeviceController::class, 'index']);
        // "Sincronizar ahora" para toda la flota (la ruta fija va antes que las de {device}).
        Route::post('devices/sync-now', SyncNowController::class)->middleware('throttle:6,1');
        Route::get('devices/{device}', [DeviceController::class, 'show']);
        Route::patch('devices/{device}', [DeviceController::class, 'update']);
        Route::delete('devices/{device}', [DeviceController::class, 'destroy']);
        Route::get('devices/{device}/usage', [DeviceController::class, 'usage']);
        Route::get('devices/{device}/bump-passes', DeviceBumpPassController::class);
        Route::get('devices/{device}/signal', [DeviceController::class, 'signal']);
        Route::put('devices/{device}/tailscale-ip', [UpdateTargetController::class, 'update']);

        // Contrasenas temporales (15 min) para Configuracion y Reiniciar/Apagar.
        Route::post('devices/{device}/temp-codes/{kind}', [TempCodeController::class, 'store'])
            ->whereIn('kind', ['settings', 'power']);

        Route::get('usage', [UsageController::class, 'index']);
        Route::get('events', [EventController::class, 'index']);

        // Version de la app de cobro por unidad y version objetivo.
        Route::get('app-versions', [AppVersionController::class, 'index']);
        Route::put('app-versions/target', [AppVersionController::class, 'updateTarget']);

        // Version del kiosko (esta app launcher) por unidad y version objetivo.
        Route::get('kiosk-versions', [KioskVersionController::class, 'index']);
        Route::put('kiosk-versions/target', [KioskVersionController::class, 'updateTarget']);

        // Actualizaciones del kiosko: se sube el APK y se instala por adb sobre Tailscale. Las rutas
        // fijas (targets) van antes que las que llevan {update}.
        Route::get('updates', [AppUpdateController::class, 'index']);
        Route::get('updates/targets', [UpdateTargetController::class, 'index']);
        // Actualizaciones programadas (rutas fijas antes que las de {update}).
        Route::get('updates/schedules', [UpdateScheduleController::class, 'index']);
        Route::post('updates/schedules', [UpdateScheduleController::class, 'store'])->middleware('throttle:20,1');
        Route::post('updates/schedules/{schedule}/cancel', [UpdateScheduleController::class, 'cancel']);
        Route::post('updates', [AppUpdateController::class, 'store'])->middleware('throttle:10,1');
        Route::delete('updates/{update}', [AppUpdateController::class, 'destroy']);
        Route::get('updates/{update}/runs', [AppUpdateRunController::class, 'index']);
        Route::post('updates/{update}/runs', [AppUpdateRunController::class, 'store'])->middleware('throttle:12,1');
        Route::post('updates/{update}/runs/cancel', [AppUpdateRunController::class, 'cancel']);
        // CSV de Tailscale -> IP de cada equipo (vista previa o aplicar).
        Route::post('tailscale/import', TailscaleImportController::class)->middleware('throttle:20,1');

        // Ubicacion en vivo: poll cada 5 s mientras la pagina esta abierta (renueva la orden) y stop al cerrar.
        Route::post('live/poll', [LiveLocationController::class, 'poll']);
        Route::post('live/stop', [LiveLocationController::class, 'stop']);

        // Control remoto de una Telpo por adb (lista cerrada de acciones) y volumen del aviso de tope.
        Route::get('control/devices', [RemoteControlController::class, 'index']);
        Route::get('control/devices/{device}', [RemoteControlController::class, 'show']);
        Route::post('control/devices/{device}/commands', [RemoteControlController::class, 'store'])->middleware('throttle:30,1');
        Route::put('control/devices/{device}/bump-volume', [RemoteControlController::class, 'setBumpVolume']);
        Route::get('control/commands/{command}', [RemoteControlController::class, 'command']);
        Route::get('bump-volume', [BumpVolumeController::class, 'show']);
        Route::put('bump-volume', [BumpVolumeController::class, 'update']);

        // Alertas de consumo del paquete de datos. Las rutas fijas van antes que las que llevan {alert}.
        Route::get('usage-alerts', [UsageAlertController::class, 'index']);
        Route::get('usage-alerts/summary', [UsageAlertController::class, 'summary']);
        Route::post('usage-alerts/seen', [UsageAlertController::class, 'markAllSeen']);
        Route::post('usage-alerts/{alert}/seen', [UsageAlertController::class, 'markSeen']);
        Route::post('usage-alerts/{alert}/resend', [UsageAlertController::class, 'resend']);

        Route::get('credentials', [CredentialController::class, 'index']);
        Route::put('credentials/{kind}', [CredentialController::class, 'update'])
            ->whereIn('kind', CredentialKind::values());

        // Topes (reductores de velocidad). Las rutas fijas van antes que las que llevan {bump}.
        // Recorridos grabados por una Telpo para descubrir topes (acelerometro + GPS).
        Route::get('bump-recordings', [BumpRecordingController::class, 'index']);
        Route::post('bump-recordings', [BumpRecordingController::class, 'store'])->middleware('throttle:20,1');
        Route::get('bump-recordings/{recording}', [BumpRecordingController::class, 'show']);
        Route::post('bump-recordings/{recording}/stop', [BumpRecordingController::class, 'stop']);
        Route::post('bump-recordings/{recording}/accept', [BumpRecordingController::class, 'accept'])->middleware('throttle:60,1');
        Route::post('bump-recordings/{recording}/discard', [BumpRecordingController::class, 'discard']);
        Route::delete('bump-recordings/{recording}', [BumpRecordingController::class, 'destroy']);
        Route::get('speed-bumps', [SpeedBumpController::class, 'index']);
        Route::get('speed-bumps/map', [SpeedBumpController::class, 'map']);
        Route::post('speed-bumps/import', [SpeedBumpController::class, 'import']);
        Route::post('speed-bumps/bulk-active', [SpeedBumpController::class, 'bulkActive'])->middleware('throttle:30,1');
        Route::post('speed-bumps', [SpeedBumpController::class, 'store']);
        Route::patch('speed-bumps/{bump}', [SpeedBumpController::class, 'update']);
        Route::delete('speed-bumps/{bump}', [SpeedBumpController::class, 'destroy']);

        // Registro permanente de pasos por topes con velocidad (todas las unidades). ?format=csv descarga.
        Route::get('bump-passes', [BumpPassController::class, 'index']);
        Route::get('map-config', MapConfigController::class);

        Route::get('bump-routes', [BumpRouteController::class, 'index']);
        Route::post('bump-routes', [BumpRouteController::class, 'store']);
        Route::patch('bump-routes/{bumpRoute}', [BumpRouteController::class, 'update']);
        Route::delete('bump-routes/{bumpRoute}', [BumpRouteController::class, 'destroy']);

        Route::get('export', ExportController::class);
    });
});

// El resto de rutas las resuelve la SPA de Vue (vue-router en modo historial).
Route::view('/{any?}', 'app')->where('any', '^(?!api/|up$).*$');

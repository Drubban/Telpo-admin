<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Alta de equipos: pocos intentos por IP (protege la clave de alta contra fuerza bruta).
        RateLimiter::for('device-enroll', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Sincronizacion: por token (cada Telpo sincroniza cada ~15 min; 30/min deja margen amplio).
        RateLimiter::for('device-sync', function (Request $request) {
            $token = (string) $request->bearerToken();

            return Limit::perMinute(30)->by($token !== '' ? hash('sha256', $token) : $request->ip());
        });

        // Pulso: uno cada ~2 min por Telpo; 20/min deja margen para reintentos y reinicios.
        RateLimiter::for('device-pulse', function (Request $request) {
            $token = (string) $request->bearerToken();

            return Limit::perMinute(20)->by($token !== '' ? hash('sha256', $token) : $request->ip());
        });

        // QR de la unidad: se pide a mano al abrir la pantalla; pocos por minuto bastan.
        RateLimiter::for('device-unit-qr', function (Request $request) {
            $token = (string) $request->bearerToken();

            return Limit::perMinute(6)->by($token !== '' ? hash('sha256', $token) : $request->ip());
        });

        // Posicion en vivo: una cada ~5 s (12/min); 40/min deja margen para reintentos.
        RateLimiter::for('device-live', function (Request $request) {
            $token = (string) $request->bearerToken();

            return Limit::perMinute(40)->by($token !== '' ? hash('sha256', $token) : $request->ip());
        });

        // Widget de escritorio: consulta cada pocos minutos; 30/min por IP deja margen y frena abusos.
        RateLimiter::for('widget', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        // Peticiones del panel de administracion.
        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->id ?: $request->ip()));
    }
}

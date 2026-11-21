<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // Con TELPO_ALLOW_HTTP=true (red local sin HTTPS) no se envian HSTS ni CSP: el navegador
        // los guardaria y despues forzaria https en esa IP.
        if (app()->isProduction() && ! config('telpo.allow_http')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            // El build de Vite sirve todo desde el mismo origen. Vue necesita estilos en linea.
            // Con TELPO_GOOGLE_MAPS_KEY se permite cargar Google Maps (script, imagenes del mapa y mosaicos).
            $maps = config('telpo.google_maps_key');
            $script = $maps ? " https://maps.googleapis.com" : '';
            $img = $maps ? " https://maps.googleapis.com https://maps.gstatic.com https://*.googleapis.com https://*.ggpht.com" : '';
            $connect = $maps ? " https://maps.googleapis.com" : '';
            $frame = $maps ? "; frame-src https://www.google.com" : '';
            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'self'; script-src 'self'{$script}; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; img-src 'self' data:{$img}; "
                ."connect-src 'self'{$connect}; frame-ancestors 'none'; base-uri 'self'; form-action 'self'{$frame}"
            );
        }

        return $response;
    }
}

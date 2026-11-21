<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Datos para dibujar el mapa de Google. La clave es de navegador: restringela por dominio/IP en Google Cloud. */
class MapConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['google_maps_key' => config('telpo.google_maps_key') ?: null]);
    }
}

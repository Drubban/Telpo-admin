<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Datos para dibujar el mapa de Mapbox. El token es publico (pk.): restringelo por URL en tu cuenta de Mapbox. */
class MapConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'mapbox_token' => config('telpo.mapbox_token') ?: null,
            'mapbox_style' => config('telpo.mapbox_style'),
        ]);
    }
}

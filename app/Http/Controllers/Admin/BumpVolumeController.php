<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Device;
use App\Support\BumpVolume;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Volumen general del aviso de tope (solo ese sonido; no el volumen de la Telpo). */
class BumpVolumeController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->payload());
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate(['volume' => ['nullable', 'integer', 'min:'.BumpVolume::MIN, 'max:'.BumpVolume::MAX]]);
        $volume = BumpVolume::normalize($request->input('volume'));

        BumpVolume::setGlobal($volume);
        AuditLog::record('bump_volume_global', $request->user()->id, null, ['volume' => $volume], $request->ip());

        return response()->json($this->payload());
    }

    private function payload(): array
    {
        $overrides = 0;
        try {
            $overrides = Device::query()->where('status', 'active')->whereNotNull('bump_volume')->count();
        } catch (\Throwable $e) {
            // Aun no se corrio la migracion: se muestra 0.
        }

        return ['volume' => BumpVolume::global(), 'min' => BumpVolume::MIN, 'max' => BumpVolume::MAX, 'devices_with_own_volume' => $overrides];
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\TailscaleIpRequest;
use App\Models\AuditLog;
use App\Models\Device;
use App\Support\KioskApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** Equipos que pueden recibir una actualizacion y su IP de Tailscale. */
class UpdateTargetController extends Controller
{
    public function index(): JsonResponse
    {
        $devices = Device::query()
            ->where('status', 'active')
            ->orderByRaw('(CASE WHEN devices.tailscale_ip IS NULL THEN 1 ELSE 0 END) ASC')
            ->orderBy('unit_number')->orderBy('id')
            ->get(['id', 'unit_number', 'label', 'tailscale_ip', 'tailscale_ip_source', 'app_version', 'app_version_code', 'last_seen_at']);

        return response()->json([
            'data' => $devices->map(fn (Device $d) => [
                'id' => $d->getRouteKey(),
                'unit_number' => $d->unit_number,
                'label' => $d->label,
                'tailscale_ip' => $d->tailscale_ip,
                'tailscale_ip_source' => $d->tailscale_ip_source,
                'app_version' => $d->app_version,
                'app_version_code' => $d->app_version_code,
                'online' => $d->isOnline(),
                'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            ])->values(),
            'target' => KioskApp::target(),
        ]);
    }

    public function update(TailscaleIpRequest $request, Device $device): JsonResponse
    {
        $ip = $request->tailscaleIp();

        DB::transaction(function () use ($device, $ip) {
            // Una IP pertenece a un solo equipo: asi nunca se manda un APK al equipo equivocado.
            if ($ip !== null) {
                Device::withTrashed()->where('tailscale_ip', $ip)->where('id', '!=', $device->id)
                    ->update(['tailscale_ip' => null, 'tailscale_ip_source' => null, 'tailscale_ip_at' => null]);
            }
            $device->tailscale_ip = $ip;
            $device->tailscale_ip_source = $ip === null ? null : 'manual';
            $device->tailscale_ip_at = $ip === null ? null : now();
            $device->save();
        });

        AuditLog::record('device_tailscale_ip', $request->user()->id, $device->getRouteKey(), ['ip' => $ip], $request->ip());

        return response()->json(['tailscale_ip' => $device->tailscale_ip, 'tailscale_ip_source' => $device->tailscale_ip_source]);
    }
}

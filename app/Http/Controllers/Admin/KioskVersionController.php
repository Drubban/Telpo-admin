<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeviceIndexRequest;
use App\Http\Requests\KioskTargetRequest;
use App\Http\Resources\DeviceResource;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Device;
use App\Support\KioskApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

/** Control de la version del kiosko (esta app launcher) instalada en cada Telpo. */
class KioskVersionController extends Controller
{
    public function index(DeviceIndexRequest $request): JsonResponse
    {
        $target = KioskApp::target();
        $state = $request->validate(['state' => ['nullable', Rule::in(['current', 'outdated', 'unknown'])]])['state'] ?? null;

        $query = Device::query()->filter($request->filters());
        if ($state) {
            $query->kioskState($state, $target['code']);
        }

        // Primero los que faltan por actualizar.
        $page = $query
            ->orderByRaw('(CASE WHEN devices.app_version_code IS NOT NULL AND devices.app_version_code >= ? THEN 1 ELSE 0 END) ASC', [$target['code'] ?? 0])
            ->orderBy('devices.unit_number')->orderBy('devices.id')
            ->paginate((int) ($request->validated('per_page') ?? 15))
            ->withQueryString();

        $count = fn (string $s) => Device::query()->kioskState($s, $target['code'])->count();

        return DeviceResource::collection($page)->additional([
            'package' => KioskApp::package(),
            'target' => $target,
            'summary' => [
                'total' => Device::count(),
                'current' => $count('current'),
                'outdated' => $count('outdated'),
                'unknown' => $count('unknown'),
            ],
        ])->response();
    }

    public function updateTarget(KioskTargetRequest $request): JsonResponse
    {
        $code = $request->validated('version_code');
        AppSetting::write(KioskApp::KEY_CODE, $code === null ? null : (string) (int) $code);
        AppSetting::write(KioskApp::KEY_NAME, $code === null ? null : ($request->validated('version_name') ?: null));

        AuditLog::record('kiosk_target_updated', $request->user()->id, KioskApp::package(), [
            'version_code' => $code, 'version_name' => $request->validated('version_name'),
        ], $request->ip());

        return response()->json(['target' => KioskApp::target()]);
    }
}

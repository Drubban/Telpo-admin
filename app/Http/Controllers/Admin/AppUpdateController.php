<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAppUpdateRequest;
use App\Models\AppUpdate;
use App\Models\AppUpdateRun;
use App\Models\AuditLog;
use App\Support\Adb;
use App\Support\KioskApp;
use App\Support\PhpLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** APK del kiosko subidos desde la web (para instalarlos por adb en las unidades). */
class AppUpdateController extends Controller
{
    public function index(): JsonResponse
    {
        AppUpdateRun::reapStale();

        $updates = AppUpdate::query()->orderByDesc('id')->limit(30)->get();
        $active = AppUpdateRun::query()
            ->whereIn('app_update_id', $updates->pluck('id'))
            ->whereIn('status', AppUpdateRun::ACTIVE)
            ->selectRaw('app_update_id, COUNT(*) AS n')
            ->groupBy('app_update_id')
            ->pluck('n', 'app_update_id');

        $version = Cache::remember('telpo.adb.version', 60, fn () => Adb::version());

        return response()->json([
            'data' => $updates->map(fn (AppUpdate $u) => $this->present($u, (int) ($active[$u->id] ?? 0)))->values(),
            'package' => KioskApp::package(),
            'adb' => ['ready' => $version !== null, 'version' => $version, 'path' => Adb::binary(), 'port' => Adb::port()],
            'limits' => [
                'max_mb' => (int) config('telpo.apk_max_mb', 200),
                'php_mb' => PhpLimits::uploadBytes() >= PHP_INT_MAX ? null : (int) floor(PhpLimits::uploadBytes() / 1048576),
            ],
        ]);
    }

    public function store(StoreAppUpdateRequest $request): JsonResponse
    {
        @set_time_limit(0);
        $file = $request->file('apk');
        $real = $file->getRealPath();

        // Revision basica: que sea un APK (ZIP con AndroidManifest.xml) y que sea el de ESTA app.
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive;
            if ($zip->open($real) !== true) {
                return $this->reject('El archivo no es un APK válido.');
            }
            $manifest = $zip->getFromName('AndroidManifest.xml');
            $zip->close();
            if ($manifest === false) {
                return $this->reject('El APK no contiene AndroidManifest.xml.');
            }
            $package = KioskApp::package();
            // El manifiesto compilado guarda el nombre del paquete en UTF-16 (o UTF-8 segun la herramienta).
            if (! str_contains($manifest, $package) && ! str_contains($manifest, mb_convert_encoding($package, 'UTF-16LE', 'UTF-8'))) {
                return $this->reject("Este APK no parece el del kiosko ({$package}). No se subió.");
            }
        }

        $hash = hash_file('sha256', $real);
        if ($existing = AppUpdate::where('sha256', $hash)->first()) {
            return $this->reject("Este mismo APK ya está subido (versión {$existing->version_name}).");
        }

        $path = Storage::disk('local')->putFileAs('apks', $file, Str::uuid()->toString().'.apk');
        if ($path === false) {
            return $this->reject('No se pudo guardar el archivo en el servidor.', 500);
        }

        $update = AppUpdate::create([
            'version_name' => $request->validated('version_name'),
            'version_code' => $request->validated('version_code'),
            'notes' => $request->validated('notes'),
            'filename' => mb_substr(basename((string) $file->getClientOriginalName()), 0, 160),
            'path' => $path,
            'size_bytes' => (int) filesize($real),
            'sha256' => $hash,
            'created_by' => $request->user()->id,
        ]);

        AuditLog::record('app_update_uploaded', $request->user()->id, $update->getRouteKey(), [
            'version_name' => $update->version_name, 'version_code' => $update->version_code, 'bytes' => $update->size_bytes,
        ], $request->ip());

        return response()->json(['data' => $this->present($update, 0)], 201);
    }

    public function destroy(Request $request, AppUpdate $update): JsonResponse
    {
        if ($update->runs()->whereIn('status', AppUpdateRun::ACTIVE)->exists()) {
            return $this->reject('Hay instalaciones en curso con esta actualización. Cancela las pendientes y espera a que terminen.');
        }

        Storage::disk('local')->delete($update->path);
        AuditLog::record('app_update_deleted', $request->user()->id, $update->getRouteKey(), ['version_name' => $update->version_name], $request->ip());
        $update->delete();

        return response()->json(['ok' => true]);
    }

    private function reject(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['apk' => [$message]]], $status);
    }

    /** @return array<string, mixed> */
    private function present(AppUpdate $u, int $active): array
    {
        return [
            'id' => $u->getRouteKey(),
            'version_name' => $u->version_name,
            'version_code' => $u->version_code,
            'notes' => $u->notes,
            'filename' => $u->filename,
            'size_bytes' => (int) $u->size_bytes,
            'sha256' => substr((string) $u->sha256, 0, 12),
            'created_at' => $u->created_at?->toIso8601String(),
            'active_runs' => $active,
        ];
    }
}

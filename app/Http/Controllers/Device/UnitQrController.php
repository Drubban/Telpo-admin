<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Device;
use App\Services\LusaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * La Telpo pide el codigo QR de SU unidad (el numero sale del registro del servidor, no de lo que mande la app)
 * para mostrarlo en pantalla y que lusa-gestion lo escanee. El servidor lo consulta a lusa-gestion con llave,
 * firma y respuesta cifrada; el codigo no se guarda aqui.
 */
class UnitQrController extends Controller
{
    public function __invoke(Request $request, LusaClient $lusa): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');

        if ($device->unit_number === null || trim((string) $device->unit_number) === '') {
            return response()->json(['message' => 'Esta Telpo no tiene número de unidad. Captúralo en Configuración y sincroniza.', 'code' => 'no_unit'], 422);
        }
        if (! $lusa->isConfigured()) {
            return response()->json(['message' => 'La conexión con lusa-gestion no está configurada en el servidor.', 'code' => 'not_configured'], 503);
        }

        try {
            $unit = $lusa->unitQr(trim((string) $device->unit_number));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'lusa_error'], 502);
        }

        AuditLog::record('unit_qr_requested', null, $device->getRouteKey(), ['unit' => $device->unit_number], $request->ip());

        return response()->json([
            'token' => $unit['token_qr'],
            'unit' => $unit['numero_economico'],
            'name' => $unit['nombre_unidad'],
        ])->header('Cache-Control', 'no-store');
    }
}

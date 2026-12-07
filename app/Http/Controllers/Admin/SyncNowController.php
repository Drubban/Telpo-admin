<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\SyncCommand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Sincronizar ahora": pide a todas las Telpo que sincronicen de inmediato (eventos, consumo, SIM,
 * version). Cada equipo atiende la orden en su siguiente pulso (cada ~2 minutos).
 */
class SyncNowController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $seq = SyncCommand::request();
        AuditLog::record('sync_requested', $request->user()->id, null, ['seq' => $seq], $request->ip());

        return response()->json(['sync' => SyncCommand::status()]);
    }
}

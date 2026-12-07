<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Orden global de "Sincronizar ahora". Es un contador: cada orden lo sube en 1. Cada Telpo consulta
 * el contador cada pocos minutos (pulso) y, si es mayor al que ya atendio, sincroniza de inmediato.
 * Un equipo sin conexion la atiende en cuanto reconecta, sin que la web tenga que reintentar.
 */
final class SyncCommand
{
    public const KEY_SEQ = 'sync_request_seq';

    public const KEY_AT = 'sync_requested_at';

    /** Una orden se considera "en curso" durante este tiempo; despues los que no respondieron se dan por ausentes. */
    private const PENDING_WINDOW_MINUTES = 30;

    /** Solo cuentan los equipos que se conectaron en los ultimos dias (los retirados no entran). */
    private const FLEET_DAYS = 7;

    public static function seq(): int
    {
        return (int) AppSetting::read(self::KEY_SEQ, '0');
    }

    /** Sube el contador y devuelve el nuevo valor. */
    public static function request(): int
    {
        return DB::transaction(function () {
            $row = AppSetting::query()->whereKey(self::KEY_SEQ)->lockForUpdate()->first();
            $next = ((int) ($row?->value ?? 0)) + 1;
            AppSetting::write(self::KEY_SEQ, (string) $next);
            AppSetting::write(self::KEY_AT, CarbonImmutable::now('UTC')->toIso8601String());

            return $next;
        });
    }

    /** @return array{seq: int, requested_at: ?string, total: int, done: int, pending: bool} */
    public static function status(): array
    {
        $seq = self::seq();
        $requestedAt = AppSetting::read(self::KEY_AT);

        $fleet = fn () => Device::query()
            ->where('status', 'active')
            ->where('last_seen_at', '>', CarbonImmutable::now('UTC')->subDays(self::FLEET_DAYS));

        $total = $fleet()->count();
        $done = $seq === 0 ? $total : $fleet()->where('sync_seq_acked', '>=', $seq)->count();

        $recent = $requestedAt !== null
            && CarbonImmutable::parse($requestedAt)->gt(CarbonImmutable::now('UTC')->subMinutes(self::PENDING_WINDOW_MINUTES));

        return [
            'seq' => $seq,
            'requested_at' => $requestedAt,
            'total' => $total,
            'done' => $done,
            'pending' => $seq > 0 && $recent && $done < $total,
        ];
    }
}

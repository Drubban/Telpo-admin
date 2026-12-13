<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use App\Support\Sql;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Device extends Model
{
    use HasHashedRouteKey;
    use SoftDeletes; // eliminar oculta el equipo; el historial se conserva

    public const HASH_SCOPE = 'device';

    public const STATUSES = ['active', 'inactive', 'released'];

    // token_hash, install_id y status no son asignables en masa: solo el codigo los define.
    protected $fillable = ['imei', 'unit_number', 'label', 'serial', 'model', 'app_version'];

    protected $hidden = ['token_hash', 'temp_secret'];

    protected function casts(): array
    {
        return [
            'nfc_enabled' => 'boolean',
            'camera_ok' => 'boolean',
            'is_device_owner' => 'boolean',
            'unit_updated_at' => 'datetime',
            'enrolled_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'bump_stats_at' => 'datetime',
            'usage_breakdown' => 'array',
            'usage_breakdown_at' => 'datetime',
            'signal_checked_at' => 'datetime',
            'temp_secret' => 'encrypted',
            'billing_app_installed' => 'boolean',
            'billing_app_checked_at' => 'datetime',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(DeviceEvent::class);
    }

    public function usageDays(): HasMany
    {
        return $this->hasMany(DataUsageDaily::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->gt(now()->subMinutes((int) config('telpo.online_minutes', 30)));
    }

    /** Agrega cycle_bytes: consumo acumulado del periodo (0 si no ha reportado). */
    public function scopeWithCycleBytes(Builder $query, string $periodStart): Builder
    {
        $totals = DB::table('data_usage_daily')
            ->select('device_id', DB::raw('MAX(total_bytes) AS cycle_bytes'), DB::raw('MAX(day) AS last_day'))
            ->where('period_start', $periodStart)
            ->groupBy('device_id');

        return $query
            ->leftJoinSub($totals, 'usage_totals', 'usage_totals.device_id', '=', 'devices.id')
            ->select('devices.*', DB::raw('COALESCE(usage_totals.cycle_bytes, 0) AS cycle_bytes'), 'usage_totals.last_day');
    }

    /**
     * Agrega day_total (acumulado al cierre de $day) y day_bytes (consumo de ese dia = acumulado
     * del dia menos el ultimo acumulado anterior del periodo). day_bytes es NULL si el equipo no
     * reporto ese dia. Se usa despues de withCycleBytes().
     */
    public function scopeWithDayBytes(Builder $query, string $periodStart, string $day): Builder
    {
        $current = DB::table('data_usage_daily')
            ->select('device_id', DB::raw('MAX(total_bytes) AS day_total'))
            ->where('period_start', $periodStart)
            ->where('day', $day)
            ->groupBy('device_id');

        // Los acumulados no bajan dentro del periodo, asi que el maximo anterior es el ultimo.
        $previous = DB::table('data_usage_daily')
            ->select('device_id', DB::raw('MAX(total_bytes) AS prev_total'))
            ->where('period_start', $periodStart)
            ->where('day', '<', $day)
            ->groupBy('device_id');

        return $query
            ->leftJoinSub($current, 'day_cur', 'day_cur.device_id', '=', 'devices.id')
            ->leftJoinSub($previous, 'day_prev', 'day_prev.device_id', '=', 'devices.id')
            ->addSelect(DB::raw(
                'CASE WHEN day_cur.day_total IS NULL THEN NULL '
                .'WHEN day_cur.day_total > COALESCE(day_prev.prev_total, 0) THEN day_cur.day_total - COALESCE(day_prev.prev_total, 0) '
                .'ELSE 0 END AS day_bytes'
            ));
    }

    /**
     * Estado de la app de cobro frente a la version objetivo ($targetCode):
     * current (al dia), outdated (desactualizada), missing (no instalada), unknown (aun sin reporte).
     */
    public function scopeBillingState(Builder $query, string $state, ?int $targetCode): Builder
    {
        return match ($state) {
            'unknown' => $query->whereNull('devices.billing_app_checked_at'),
            'missing' => $query->where('devices.billing_app_installed', false),
            'outdated' => $query->where('devices.billing_app_installed', true)
                ->where(fn ($w) => $w->whereNull('devices.billing_app_version_code')
                    ->orWhere('devices.billing_app_version_code', '<', $targetCode ?? 0)),
            'current' => $query->where('devices.billing_app_installed', true)
                ->where('devices.billing_app_version_code', '>=', $targetCode ?? 0),
            default => $query,
        };
    }

    /**
     * Estado del kiosko frente a la version objetivo ($targetCode): current (al dia), outdated
     * (desactualizado) o unknown (sin conexion aun, o la flota todavia no reporta codigo de version).
     */
    public function scopeKioskState(Builder $query, string $state, ?int $targetCode): Builder
    {
        if ($targetCode === null) {
            return match ($state) {
                'unknown' => $query->where(fn ($w) => $w->whereNull('devices.last_seen_at')->orWhereNull('devices.app_version_code')),
                'current' => $query->whereNotNull('devices.last_seen_at')->whereNotNull('devices.app_version_code'),
                'outdated' => $query->whereRaw('1 = 0'),
                default => $query,
            };
        }

        return match ($state) {
            'unknown' => $query->whereNull('devices.last_seen_at'),
            'outdated' => $query->whereNotNull('devices.last_seen_at')
                ->where(fn ($w) => $w->whereNull('devices.app_version_code')->orWhere('devices.app_version_code', '<', $targetCode)),
            'current' => $query->whereNotNull('devices.last_seen_at')->where('devices.app_version_code', '>=', $targetCode),
            default => $query,
        };
    }

    /**
     * Filtros comunes de tablas y exportes. Todo va con parametros; el texto libre se escapa para
     * LIKE y las columnas de orden salen de una lista cerrada.
     *
     * @param  array<string, mixed>  $f
     */
    public function scopeFilter(Builder $query, array $f): Builder
    {
        if (! empty($f['q'])) {
            $like = Sql::like((string) $f['q']);
            $query->where(function (Builder $w) use ($like) {
                $w->whereRaw("LOWER(COALESCE(devices.imei, '')) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(devices.unit_number, '')) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(devices.label, '')) LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(devices.serial, '')) LIKE ? ESCAPE '\\'", [$like]);
            });
        }

        if (! empty($f['status'])) {
            $query->where('devices.status', $f['status']);
        }

        if (! empty($f['unit'])) {
            $query->where('devices.unit_number', $f['unit']);
        }

        if (($f['online'] ?? null) === 'yes') {
            $query->where('devices.last_seen_at', '>', now()->subMinutes((int) config('telpo.online_minutes', 30)));
        } elseif (($f['online'] ?? null) === 'no') {
            $query->where(function (Builder $w) {
                $w->whereNull('devices.last_seen_at')
                    ->orWhere('devices.last_seen_at', '<=', now()->subMinutes((int) config('telpo.online_minutes', 30)));
            });
        }

        if (($f['nfc'] ?? null) === 'problem') {
            $query->where(function (Builder $w) {
                $w->where('devices.nfc_enabled', false)->orWhere('devices.camera_ok', false);
            });
        }

        // Semaforo de red en amarillo o rojo (>= 1) en datos moviles o en Wi-Fi.
        if (($f['signal'] ?? null) === 'mobile') {
            $query->where('devices.signal_mobile', '>=', 1);
        } elseif (($f['signal'] ?? null) === 'wifi') {
            $query->where('devices.signal_wifi', '>=', 1);
        }

        return $query;
    }
}

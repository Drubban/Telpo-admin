<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Intento de instalar una actualizacion (AppUpdate) en un equipo por adb. */
class AppUpdateRun extends Model
{
    use HasHashedRouteKey;

    public const HASH_SCOPE = 'updaterun';

    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const SUCCESS = 'success';
    public const FAILED = 'failed';
    public const UNREACHABLE = 'unreachable';
    public const UNAUTHORIZED = 'unauthorized';
    public const CANCELLED = 'cancelled';

    /** Estados en los que el intento sigue vivo. */
    public const ACTIVE = [self::PENDING, self::RUNNING];

    /** Estados que se pueden reintentar. */
    public const RETRYABLE = [self::FAILED, self::UNREACHABLE, self::UNAUTHORIZED, self::CANCELLED];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function appUpdate(): BelongsTo
    {
        return $this->belongsTo(AppUpdate::class, 'app_update_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    /**
     * Marca como fallidos los intentos que quedaron "instalando" porque el proceso se corto
     * (se apago el servidor, por ejemplo). Se llama al consultar el estado.
     */
    public static function reapStale(): void
    {
        $limit = (int) config('telpo.adb.install_timeout', 420) + 180;
        static::where('status', self::RUNNING)
            ->where('started_at', '<', now()->subSeconds($limit))
            ->update([
                'status' => self::FAILED,
                'message' => 'Se interrumpió (el proceso de instalación dejó de responder).',
                'finished_at' => now(),
            ]);
    }
}

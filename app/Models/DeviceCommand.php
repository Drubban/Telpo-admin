<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Orden remota a una unidad (se ejecuta por adb sobre Tailscale). */
class DeviceCommand extends Model
{
    use HasHashedRouteKey;

    public const HASH_SCOPE = 'devcmd';

    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const SUCCESS = 'success';
    public const FAILED = 'failed';
    public const UNREACHABLE = 'unreachable';
    public const UNAUTHORIZED = 'unauthorized';

    public const ACTIVE = [self::PENDING, self::RUNNING];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['result' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    /** Marca como fallidas las ordenes que quedaron "en curso" porque el proceso se corto. */
    public static function reapStale(): void
    {
        static::where('status', self::RUNNING)
            ->where('started_at', '<', now()->subMinutes(5))
            ->update([
                'status' => self::FAILED,
                'message' => 'Se interrumpió (el proceso dejó de responder).',
                'finished_at' => now(),
            ]);
        // En cola sin que ningun proceso la tomara: el proceso en segundo plano no arranco.
        static::where('status', self::PENDING)
            ->where('created_at', '<', now()->subMinutes(5))
            ->update([
                'status' => self::FAILED,
                'message' => 'Nadie tomó la orden (el proceso en segundo plano no arrancó).',
                'finished_at' => now(),
            ]);
    }
}

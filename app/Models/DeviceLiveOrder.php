<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Orden de seguir en vivo a una unidad. Caduca sola (la pagina la renueva mientras esta abierta). */
class DeviceLiveOrder extends Model
{
    /** Segundos que dura la orden sin renovarse: mas que el pulso de la Telpo (2 min) para que le alcance a llegar. */
    public const TTL_S = 170;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** Segundos que faltan para que caduque la orden de esta unidad, o null si no hay. */
    public static function secondsLeft(int $deviceId): ?int
    {
        $ends = static::query()->where('device_id', $deviceId)->where('ends_at', '>', now())->value('ends_at');
        if ($ends === null) {
            return null;
        }

        return max(1, (int) now()->diffInSeconds($ends, false));
    }
}

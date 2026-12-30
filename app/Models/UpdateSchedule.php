<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Actualizacion programada: a la hora indicada el servidor la pone en cola para las unidades. */
class UpdateSchedule extends Model
{
    use HasHashedRouteKey;

    public const HASH_SCOPE = 'updsched';

    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const FINISHED = 'finished';
    public const CANCELLED = 'cancelled';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'run_at' => 'datetime',
            'retry_until' => 'datetime',
            'last_dispatch_at' => 'datetime',
            'device_ids' => 'array',
        ];
    }

    /** Ids numericos de las unidades elegidas; vacio = todas las que apliquen segun el alcance. */
    public function chosenDeviceIds(): array
    {
        return array_values(array_filter(array_map('intval', $this->device_ids ?? [])));
    }

    /** Alcance que entiende UpdateQueue: "elegidas" se comporta como "solo las que no la tienen". */
    public function queueScope(): string
    {
        return $this->scope === 'selected' ? 'missing' : $this->scope;
    }

    public function appUpdate(): BelongsTo
    {
        return $this->belongsTo(AppUpdate::class, 'app_update_id');
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Recorrido grabado por una Telpo para mapear topes nuevos. */
class BumpRecording extends Model
{
    use HasHashedRouteKey;

    public const HASH_SCOPE = 'bumprec';

    public const ACTIVE = 'active';

    public const FINISHED = 'finished';

    protected $fillable = ['device_id', 'name', 'status', 'started_at', 'ends_at', 'finished_at', 'created_by', 'diag'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ends_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    public function points(): HasMany
    {
        return $this->hasMany(BumpRecordingPoint::class, 'recording_id');
    }

    public function hits(): HasMany
    {
        return $this->hasMany(BumpRecordingHit::class, 'recording_id');
    }

    public function isRunning(): bool
    {
        return $this->status === self::ACTIVE && $this->ends_at->isFuture();
    }
}

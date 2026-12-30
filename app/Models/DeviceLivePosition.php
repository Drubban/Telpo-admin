<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ultima posicion en vivo de una unidad (sin historial). */
class DeviceLivePosition extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['fix_at' => 'datetime', 'received_at' => 'datetime'];
    }
}

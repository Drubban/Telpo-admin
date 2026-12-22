<?php

namespace App\Models;

use App\Models\Concerns\HasHashedRouteKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** APK del kiosko subido desde la web. El archivo vive en el disco privado (storage/app/private/apks). */
class AppUpdate extends Model
{
    use HasHashedRouteKey;

    public const HASH_SCOPE = 'appupdate';

    protected $guarded = [];

    public function runs(): HasMany
    {
        return $this->hasMany(AppUpdateRun::class);
    }

    public function absolutePath(): string
    {
        return Storage::disk('local')->path($this->path);
    }
}

<?php

namespace App\Http\Requests;

use App\Models\Device;
use App\Support\Hid;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Pide instalar una actualizacion: en equipos elegidos, en todos, en los que faltan o reintentar fallidos. */
class InstallUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'scope' => ['required', Rule::in(['selected', 'all', 'missing', 'failed'])],
            'device_ids' => ['required_if:scope,selected', 'nullable', 'array', 'max:500'],
            'device_ids.*' => ['string', 'max:40'],
        ];
    }

    /** @return list<int> ids numericos de los equipos elegidos (los hashes invalidos se descartan) */
    public function deviceIds(): array
    {
        $ids = [];
        foreach ((array) $this->input('device_ids', []) as $hash) {
            $id = Hid::decode(Device::HASH_SCOPE, is_string($hash) ? $hash : null);
            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}

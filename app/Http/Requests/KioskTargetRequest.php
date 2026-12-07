<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Version objetivo del kiosko. Sin codigo = automatica (la mas alta de la flota). */
class KioskTargetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'version_code' => ['nullable', 'integer', 'min:1', 'max:2000000000'],
            'version_name' => ['nullable', 'string', 'max:40'],
        ];
    }
}

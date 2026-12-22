<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** CSV exportado de Tailscale. Sin "apply" solo se muestra lo que se cambiaria. */
class TailscaleImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
            'apply' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Selecciona el CSV que descargas de Tailscale (Machines > Download CSV).',
            'file.extensions' => 'El archivo debe ser .csv',
            'file.max' => 'El CSV pesa demasiado (máximo 2 MB).',
        ];
    }
}

<?php

namespace App\Http\Requests;

use App\Support\PhpLimits;
use Illuminate\Foundation\Http\FormRequest;

/** Subida de un APK del kiosko para instalarlo en las unidades. */
class StoreAppUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        // Si el archivo supera post_max_size, PHP descarta TODO el formulario: se avisa con un mensaje claro.
        if ($this->exceedsPostLimit()) {
            return ['apk' => ['required']];
        }
        $maxKb = max(1, (int) config('telpo.apk_max_mb', 200)) * 1024;

        return [
            'version_name' => ['required', 'string', 'max:40', 'regex:/^[\pL\pN .\-_+()]+$/u'],
            'version_code' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'notes' => ['nullable', 'string', 'max:500'],
            'apk' => ['required', 'file', "max:{$maxKb}"],
        ];
    }

    public function messages(): array
    {
        return [
            'apk.required' => $this->exceedsPostLimit()
                ? 'El archivo supera el límite de PHP (post_max_size = '.ini_get('post_max_size').'). Súbelo en php.ini y reinicia el servidor.'
                : 'Selecciona el archivo APK.',
            'apk.uploaded' => 'PHP no pudo recibir el archivo (upload_max_filesize = '.ini_get('upload_max_filesize').'). Súbelo en php.ini y reinicia el servidor.',
            'apk.max' => 'El APK pesa más de '.(int) config('telpo.apk_max_mb', 200).' MB (TELPO_APK_MAX_MB).',
            'version_name.required' => 'Escribe el nombre de la versión (ej. 6.4.2).',
            'version_name.regex' => 'El nombre de la versión solo admite letras, números, espacios y . - _ + ( )',
        ];
    }

    public function after(): array
    {
        return [
            function ($validator) {
                $file = $this->file('apk');
                if ($file !== null && strtolower((string) $file->getClientOriginalExtension()) !== 'apk') {
                    $validator->errors()->add('apk', 'El archivo debe ser un APK (.apk).');
                }
            },
        ];
    }

    private function exceedsPostLimit(): bool
    {
        $length = (int) $this->server('CONTENT_LENGTH');
        $max = PhpLimits::bytes(ini_get('post_max_size'));

        return $length > 0 && $max < PHP_INT_MAX && $length > $max;
    }
}

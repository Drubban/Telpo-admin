<?php

namespace App\Http\Requests;

use App\Support\Adb;
use Illuminate\Foundation\Http\FormRequest;

/** IP de Tailscale de un equipo, capturada a mano. Vacio = quitarla. */
class TailscaleIpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'ip' => ['present', 'nullable', 'string', 'max:45', function ($attribute, $value, $fail) {
                if ($value !== null && $value !== '' && ! Adb::isTailscaleIp(trim($value))) {
                    $fail('La IP debe ser de Tailscale (100.64.x.x a 100.127.x.x).');
                }
            }],
        ];
    }

    public function tailscaleIp(): ?string
    {
        $ip = trim((string) $this->input('ip'));

        return $ip === '' ? null : $ip;
    }
}

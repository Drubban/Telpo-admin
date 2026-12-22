<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Valida el sobre de la sincronizacion. Cada evento se valida despues, uno por uno, en
 * DeviceSyncService: un evento malo se descarta sin tumbar el lote completo.
 */
class SyncRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'imei' => ['nullable', 'regex:/^\d{14,16}$/'],
            'unit_number' => ['nullable', 'string', 'max:40', 'regex:/^[\pL\pN _.\-\/#]+$/u'],
            'unit_updated_at_ms' => ['nullable', 'integer', 'min:0'],
            'serial' => ['nullable', 'string', 'max:64'],
            'phone_number' => ['nullable', 'string', 'regex:/^\+?\d{7,15}$/'],
            'sim_iccid' => ['nullable', 'string', 'regex:/^\d{18,22}$/'],
            'model' => ['nullable', 'string', 'max:64'],
            'app_version' => ['nullable', 'string', 'max:32'],
            'app_version_code' => ['nullable', 'integer', 'min:0', 'max:2000000000'],
            'sim_read_status' => ['nullable', 'string', 'in:ok,hidden,no_permission,sim_absent,not_ready,no_telephony'],
            'nfc_enabled' => ['nullable', 'boolean'],
            'camera_ok' => ['nullable', 'boolean'],
            'is_device_owner' => ['nullable', 'boolean'],
            'bumps_version' => ['nullable', 'string', 'max:40'],
            'bump_stats' => ['nullable', 'array'],
            'bump_stats.count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'bump_stats.alerts_today' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'bump_stats.gps_status' => ['nullable', 'in:ok,gps_off,no_permission,no_fix,no_bumps,not_running'],
            'billing_app' => ['nullable', 'array'],
            'billing_app.package' => ['nullable', 'string', 'max:120'],
            'billing_app.installed' => ['nullable', 'boolean'],
            'billing_app.version_name' => ['nullable', 'string', 'max:40'],
            'billing_app.version_code' => ['nullable', 'integer', 'min:0'],
            'temp_secret_version' => ['nullable', 'integer', 'min:0'],
            'signal' => ['nullable', 'array'],
            'signal.samples' => ['nullable', 'array', 'max:150'],
            'signal.samples.*.at_ms' => ['required_with:signal.samples', 'integer', 'min:1'],
            'signal.samples.*.mobile' => ['required_with:signal.samples', 'integer', 'between:0,2'],
            'signal.samples.*.wifi' => ['required_with:signal.samples', 'integer', 'between:0,2'],
            'signal.samples.*.mobile_rtt_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            'signal.samples.*.wifi_rtt_ms' => ['nullable', 'integer', 'min:0', 'max:600000'],
            'signal.samples.*.mobile_reason' => ['nullable', 'string', 'in:ok,slow,unstable,no_internet,off'],
            'signal.samples.*.wifi_reason' => ['nullable', 'string', 'in:ok,slow,unstable,no_internet,off'],
            'credential_versions' => ['nullable', 'array'],
            'credential_versions.*' => ['integer', 'min:0'],
            'events' => ['nullable', 'array', 'max:200'],
            // IP de Tailscale del equipo: la web la usa para mandarle actualizaciones por adb.
            'tailscale_ip' => ['nullable', 'ip'],
            'usage' => ['nullable', 'array'],
            'usage.period_start_ms' => ['required_with:usage', 'integer', 'min:1'],
            'usage.rx_bytes' => ['required_with:usage', 'integer', 'min:0'],
            'usage.tx_bytes' => ['required_with:usage', 'integer', 'min:0'],
            'usage.sampled_at_ms' => ['nullable', 'integer', 'min:1'],
            // Acumulado del periodo al cierre de cada dia que paso sin sincronizar.
            'usage.history' => ['nullable', 'array', 'max:40'],
            'usage.history.*.day' => ['required_with:usage.history', 'date_format:Y-m-d'],
            'usage.history.*.rx_bytes' => ['required_with:usage.history', 'integer', 'min:0'],
            'usage.history.*.tx_bytes' => ['required_with:usage.history', 'integer', 'min:0'],
            'usage.apps' => ['nullable', 'array', 'max:30'],
            'usage.apps.*.package' => ['required_with:usage.apps', 'string', 'max:120'],
            'usage.apps.*.label' => ['nullable', 'string', 'max:80'],
            'usage.apps.*.rx_bytes' => ['required_with:usage.apps', 'integer', 'min:0'],
            'usage.apps.*.tx_bytes' => ['required_with:usage.apps', 'integer', 'min:0'],
        ];
    }
}

<?php

namespace App\Services;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class EnrollmentService
{
    public function __construct(
        private readonly CredentialService $credentials,
        private readonly DeviceMergeService $merger,
    ) {}

    /**
     * Da de alta (o vuelve a dar de alta) un equipo y devuelve su token en claro, que solo se
     * entrega una vez. Si la app se reinstala, el equipo se reconoce por install_id, IMEI o numero de serie y
     * conserva su historial; el token anterior deja de funcionar.
     *
     * @param  array<string, mixed>  $data
     * @return array{device: Device, token: string}
     */
    public function enroll(array $data, ?string $ip): array
    {
        return DB::transaction(function () use ($data, $ip) {
            $now = CarbonImmutable::now('UTC');

            // Se busca el registro del mismo equipo por install_id, IMEI o numero de serie (incluidos
            // los eliminados desde la web). Si la app se reinstala, el install_id cambia pero el IMEI
            // y el serie no: asi se reutiliza el registro y no queda un duplicado.
            $byInstall = Device::withTrashed()->where('install_id', $data['install_id'])->first();
            $byImei = ! empty($data['imei']) ? Device::withTrashed()->where('imei', $data['imei'])->first() : null;
            $bySerial = ! empty($data['serial']) ? Device::withTrashed()->where('serial', $data['serial'])->orderByDesc('last_seen_at')->first() : null;

            $device = $byInstall ?? $byImei ?? $bySerial ?? new Device;

            // Un equipo desactivado desde la web no puede volver a darse de alta solo.
            foreach ([$byInstall, $byImei, $bySerial] as $candidate) {
                if ($candidate !== null && $candidate->status === 'inactive') {
                    abort(403, 'Equipo desactivado');
                }
            }
            if ($device->trashed()) {
                $device->restore();
            }

            $token = bin2hex(random_bytes(32));

            $device->install_id = $data['install_id'];
            $device->token_hash = hash('sha256', $token);
            $device->fill(array_filter([
                'app_version' => $data['app_version'] ?? null,
                'model' => $data['model'] ?? null,
                'serial' => $data['serial'] ?? null,
            ], fn ($value) => $value !== null));

            if (! empty($data['unit_number']) && $device->unit_number === null) {
                $device->unit_number = $data['unit_number'];
                $device->unit_updated_at = $now;
            }

            $device->status = 'active';
            $device->enrolled_at = $now;
            $device->last_seen_at = $now;
            $device->last_ip = $ip;
            $device->save();

            // Si el IMEI y el serie apuntaban a registros distintos, se unen en el que quedo vigente.
            foreach ([$byInstall, $byImei, $bySerial] as $other) {
                if ($other !== null && ! $other->is($device) && $other->exists) {
                    $this->merger->merge($device, $other->fresh() ?? $other, null, $ip);
                }
            }

            // El IMEI se asigna al final: si estaba en un registro que se acaba de unir, ya quedo libre.
            if (! empty($data['imei']) && $device->imei !== $data['imei']
                && ! Device::withTrashed()->where('imei', $data['imei'])->where('id', '!=', $device->id)->exists()) {
                $device->imei = $data['imei'];
                $device->save();
            }

            return ['device' => $device, 'token' => $token];
        });
    }
}

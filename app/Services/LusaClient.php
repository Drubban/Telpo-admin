<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Cliente de la integracion con lusa-gestion: pide el codigo QR (token) de una unidad.
 *
 * Seguridad (lo mismo que exige lusa-gestion, ver su config/integraciones.php):
 *  - llave de API en X-Integration-Key,
 *  - firma HMAC-SHA256 de metodo, ruta, fecha, nonce y hash del cuerpo (la clave de firma se deriva del secreto),
 *  - respuesta cifrada con AES-256-GCM, atada al nonce de la peticion; si no descifra, se descarta.
 * Los valores viven solo en el .env (LUSA_URL, LUSA_API_KEY, LUSA_SECRET); nada va en el codigo.
 */
class LusaClient
{
    private const PATH = '/api/integraciones/telpo/unidad-qr';

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && (string) config('telpo.lusa.api_key') !== '' && $this->secret() !== null;
    }

    /**
     * @return array{token_qr: string, numero_economico: string, nombre_unidad: ?string}
     *
     * @throws RuntimeException con un mensaje apto para mostrar (sin datos sensibles)
     */
    public function unitQr(string $unitNumber): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('La conexión con lusa-gestion no está configurada en el servidor.');
        }
        $secret = $this->secret();

        $body = json_encode(['numero' => $unitNumber], JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $message = implode("\n", ['POST', self::PATH, $timestamp, $nonce, hash('sha256', $body)]);
        $signature = hash_hmac('sha256', $message, hash_hkdf('sha256', $secret, 32, 'telpo-integracion-firma'));

        try {
            $response = Http::timeout((int) config('telpo.lusa.timeout', 8))
                ->withHeaders([
                    'X-Integration-Key' => (string) config('telpo.lusa.api_key'),
                    'X-Integration-Timestamp' => $timestamp,
                    'X-Integration-Nonce' => $nonce,
                    'X-Integration-Signature' => $signature,
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($this->baseUrl().self::PATH);
        } catch (ConnectionException) {
            throw new RuntimeException('No se pudo conectar con lusa-gestion.');
        }

        if ($response->status() === 404 && ($response->json('codigo') ?? null) === 'no_encontrada') {
            throw new RuntimeException('lusa-gestion no tiene una unidad con ese número.');
        }
        if ($response->status() === 409) {
            throw new RuntimeException('En lusa-gestion hay varias unidades que coinciden con ese número.');
        }
        if ($response->status() === 401) {
            throw new RuntimeException('lusa-gestion rechazó la llave o la firma. Revisa LUSA_API_KEY y LUSA_SECRET.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('lusa-gestion respondió con un error ('.$response->status().').');
        }

        $data = $this->decrypt((array) $response->json(), $secret, $nonce);
        if (! is_string($data['token_qr'] ?? null) || $data['token_qr'] === '') {
            throw new RuntimeException('La respuesta de lusa-gestion no trae el código.');
        }
        // La respuesta debe ser reciente: una respuesta cifrada vieja que se reinyecte se descarta.
        if (abs(time() - (int) ($data['emitido'] ?? 0)) > 120) {
            throw new RuntimeException('La respuesta de lusa-gestion es demasiado vieja. Revisa la hora de ambos servidores.');
        }

        return [
            'token_qr' => $data['token_qr'],
            'numero_economico' => (string) ($data['numero_economico'] ?? $unitNumber),
            'nombre_unidad' => isset($data['nombre_unidad']) ? (string) $data['nombre_unidad'] : null,
        ];
    }

    private function decrypt(array $envelope, string $secret, string $nonce): array
    {
        $iv = base64_decode((string) ($envelope['iv'] ?? ''), true);
        $ct = base64_decode((string) ($envelope['ct'] ?? ''), true);
        $tag = base64_decode((string) ($envelope['tag'] ?? ''), true);
        if ($iv === false || $ct === false || $tag === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new RuntimeException('La respuesta de lusa-gestion no tiene el formato esperado.');
        }

        $key = hash_hkdf('sha256', $secret, 32, 'telpo-integracion-cifrado');
        $plain = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $nonce);
        if ($plain === false) {
            throw new RuntimeException('No se pudo verificar la respuesta de lusa-gestion (secreto distinto o respuesta alterada).');
        }
        $data = json_decode($plain, true);

        return is_array($data) ? $data : [];
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('telpo.lusa.url'), '/');
    }

    /** Secreto compartido en bytes, o null si falta o no mide 32 bytes. */
    private function secret(): ?string
    {
        $raw = base64_decode((string) config('telpo.lusa.secret'), true);

        return $raw !== false && strlen($raw) >= 32 ? $raw : null;
    }
}

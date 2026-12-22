<?php

namespace App\Support;

/**
 * Lee el CSV que exporta Tailscale (Machines > Download CSV) y saca, de cada equipo Android, el
 * numero de unidad (por el nombre, ej. "132-citrus" = unidad 132) y su IP 100.x.
 */
final class TailscaleCsv
{
    /**
     * Unidad que indica el nombre de la maquina: "132-citrus" -> "132", "c152-citrus" -> "152".
     * Nombres como "t20" o "servidor-drubban" no son unidades y devuelven null.
     */
    public static function unitFromName(string $name): ?string
    {
        return preg_match('/^c?(\d{1,6})-[a-z]/i', trim($name), $m) === 1 ? $m[1] : null;
    }

    /**
     * @return list<array{name: string, unit: ?string, ip: string, online: bool, last_seen: ?string}>
     *
     * @throws \InvalidArgumentException si el archivo no parece el CSV de Tailscale
     */
    public static function parse(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \InvalidArgumentException('No se pudo leer el archivo.');
        }

        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if (! is_array($header)) {
                throw new \InvalidArgumentException('El archivo está vacío.');
            }
            $columns = [];
            foreach ($header as $i => $label) {
                // Quita el BOM que a veces trae la primera columna.
                $columns[mb_strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $label)))] = $i;
            }
            foreach (['device name', 'tailscale ips'] as $required) {
                if (! isset($columns[$required])) {
                    throw new \InvalidArgumentException('No parece el CSV de Tailscale (faltan las columnas "Device name" y "Tailscale IPs").');
                }
            }

            $rows = [];
            while (($line = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                $name = trim((string) ($line[$columns['device name']] ?? ''));
                if ($name === '') {
                    continue;
                }
                $os = mb_strtolower(trim((string) ($line[$columns['os'] ?? -1] ?? 'android')));
                if ($os !== '' && $os !== 'android') {
                    continue; // PC y servidor no son Telpo
                }
                $ip = null;
                foreach (explode(',', (string) ($line[$columns['tailscale ips']] ?? '')) as $candidate) {
                    if (Adb::isTailscaleIp(trim($candidate))) {
                        $ip = trim($candidate);
                        break;
                    }
                }
                if ($ip === null) {
                    continue;
                }
                $lastSeen = trim((string) ($line[$columns['last seen'] ?? -1] ?? ''));
                $rows[] = [
                    'name' => $name,
                    'unit' => self::unitFromName($name),
                    'ip' => $ip,
                    // En blanco = conectado ahora mismo.
                    'online' => $lastSeen === '',
                    'last_seen' => $lastSeen === '' ? null : $lastSeen,
                ];
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }
}

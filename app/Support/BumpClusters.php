<?php

namespace App\Support;

/**
 * Agrupa los golpes de un recorrido en topes candidatos. Dos golpes son el mismo tope si estan a
 * pocos metros Y van en el mismo sentido: asi la ida y la vuelta (carriles distintos, a veces
 * separados por varios metros) quedan como topes distintos.
 */
final class BumpClusters
{
    /** Distancia maxima (m) entre un golpe y el centro de un grupo. */
    public const RADIUS_M = 15.0;

    /** Diferencia maxima de rumbo (grados) para considerarlos el mismo sentido. */
    public const HEADING_TOLERANCE = 50.0;

    /** Dos golpes del mismo grupo separados menos de esto (s) son la misma pasada. */
    public const SAME_PASS_S = 60;

    /**
     * @param  list<array{id:int,t_ms:int,lat:float,lng:float,bearing:?int,speed_kmh:?int,p2p:float,status:string}>  $hits
     * @return list<array<string, mixed>>
     */
    public static function build(array $hits): array
    {
        usort($hits, fn ($a, $b) => $a['t_ms'] <=> $b['t_ms']);

        /** @var list<array<string, mixed>> $groups */
        $groups = [];
        foreach ($hits as $hit) {
            $best = null;
            $bestDist = self::RADIUS_M;
            foreach ($groups as $i => $g) {
                $d = Geo::distanceM($hit['lat'], $hit['lng'], $g['lat'], $g['lng']);
                if ($d > $bestDist) {
                    continue;
                }
                if ($hit['bearing'] !== null && $g['bearing'] !== null && self::angleDiff($hit['bearing'], $g['bearing']) > self::HEADING_TOLERANCE) {
                    continue;
                }
                $best = $i;
                $bestDist = $d;
            }

            if ($best === null) {
                $groups[] = ['hits' => [$hit], 'lat' => $hit['lat'], 'lng' => $hit['lng'], 'bearing' => $hit['bearing']];
                continue;
            }
            $groups[$best]['hits'][] = $hit;
            [$groups[$best]['lat'], $groups[$best]['lng']] = self::centroid($groups[$best]['hits']);
            $groups[$best]['bearing'] = self::meanBearing($groups[$best]['hits']);
        }

        $out = [];
        foreach ($groups as $g) {
            $out[] = self::summarize($g);
        }
        usort($out, fn ($a, $b) => [$b['passes'], $b['max_p2p'] ?? 0] <=> [$a['passes'], $a['max_p2p'] ?? 0]);

        return $out;
    }

    /** @param array<string, mixed> $g */
    private static function summarize(array $g): array
    {
        $hits = $g['hits'];
        $passes = 0;
        $lastT = null;
        foreach ($hits as $h) { // ya vienen ordenados por hora
            if ($lastT === null || ($h['t_ms'] - $lastT) / 1000 > self::SAME_PASS_S) {
                $passes++;
            }
            $lastT = $h['t_ms'];
        }
        $speeds = array_values(array_filter(array_column($hits, 'speed_kmh'), fn ($v) => $v !== null));
        // La fuerza solo se promedia con golpes del sensor; los marcados a mano no la tienen.
        $sensorHits = array_filter($hits, fn ($h) => ($h['source'] ?? 'sensor') !== 'manual');
        $p2ps = array_column($sensorHits, 'p2p');
        $manual = count($hits) - count($sensorHits);

        return [
            'lat' => round($g['lat'], 6),
            'lng' => round($g['lng'], 6),
            'bearing' => $g['bearing'],
            'passes' => $passes,
            'hits' => count($hits),
            'manual' => $manual,
            'max_p2p' => $p2ps ? round(max($p2ps), 1) : null,
            'avg_p2p' => $p2ps ? round(array_sum($p2ps) / count($p2ps), 1) : null,
            'avg_speed_kmh' => $speeds ? (int) round(array_sum($speeds) / count($speeds)) : null,
            'hit_ids' => array_column($hits, 'id'),
            // accepted solo si todos sus golpes ya se convirtieron en tope
            'accepted' => count(array_filter($hits, fn ($h) => $h['status'] === 'accepted')) === count($hits),
        ];
    }

    /** @param list<array{lat:float,lng:float}> $hits @return array{0:float,1:float} */
    public static function centroid(array $hits): array
    {
        $n = count($hits);

        return [array_sum(array_column($hits, 'lat')) / $n, array_sum(array_column($hits, 'lng')) / $n];
    }

    /** Rumbo medio circular (350 y 10 dan 0, no 180). Null si ningun golpe trae rumbo. @param list<array{bearing:?int}> $hits */
    public static function meanBearing(array $hits): ?int
    {
        $sin = $cos = 0.0;
        $n = 0;
        foreach ($hits as $h) {
            if ($h['bearing'] === null) {
                continue;
            }
            $sin += sin(deg2rad($h['bearing']));
            $cos += cos(deg2rad($h['bearing']));
            $n++;
        }
        if ($n === 0) {
            return null;
        }

        return ((int) round(rad2deg(atan2($sin, $cos))) + 360) % 360;
    }

    public static function angleDiff(float $a, float $b): float
    {
        $d = fmod(abs($a - $b), 360.0);

        return $d > 180.0 ? 360.0 - $d : $d;
    }
}

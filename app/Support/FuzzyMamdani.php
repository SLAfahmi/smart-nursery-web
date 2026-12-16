<?php

namespace App\Support;

/**
 * Port dari prosesFuzzyMamdani() di firmware (src/fuzzy_logic.cpp). Batas himpunan dan
 * aturan harus sama dengan firmware; hasil di alat bisa beda sangat kecil karena float 32-bit.
 */
final class FuzzyMamdani
{
    /** Durasi maksimal pada semesta output (detik) */
    public const MAX_DURATION = 222;

    /** Aturan [tanah][suhu] => output untuk cahaya [redup, sedang, terang] */
    private const RULES = [
        'kering' => [
            'dingin' => ['sedang', 'sedang', 'lama'],
            'normal' => ['sedang', 'lama', 'lama'],
            'panas' => ['lama', 'lama', 'lama'],
        ],
        'lembab' => [
            'dingin' => ['pendek', 'pendek', 'pendek'],
            'normal' => ['pendek', 'pendek', 'sedang'],
            'panas' => ['sedang', 'sedang', 'sedang'],
        ],
        'basah' => [
            'dingin' => ['mati', 'mati', 'mati'],
            'normal' => ['mati', 'mati', 'mati'],
            'panas' => ['mati', 'mati', 'mati'],
        ],
    ];

    /** Durasi penyiraman (detik) dari kelembaban tanah (%), suhu (°C), dan cahaya (lux) */
    public static function duration(float $soil, float $temperature, float $light): float
    {
        $soilSets = [
            'kering' => self::falling($soil, 30, 45),
            'lembab' => self::trapezoid($soil, 30, 45, 50, 65),
            'basah' => self::rising($soil, 50, 65),
        ];
        $temperatureSets = [
            'dingin' => self::falling($temperature, 22, 26),
            'normal' => self::trapezoid($temperature, 24, 28, 28, 32),
            'panas' => self::rising($temperature, 30, 35),
        ];
        $lightSets = [
            self::falling($light, 5000, 25000),
            self::trapezoid($light, 5000, 35000, 35000, 65000),
            self::rising($light, 45000, 65000),
        ];

        $strength = ['mati' => 0.0, 'pendek' => 0.0, 'sedang' => 0.0, 'lama' => 0.0];
        foreach (self::RULES as $soilSet => $byTemperature) {
            foreach ($byTemperature as $temperatureSet => $outputs) {
                foreach ($outputs as $i => $output) {
                    $strength[$output] = max(
                        $strength[$output],
                        min($soilSets[$soilSet], $temperatureSets[$temperatureSet], $lightSets[$i]),
                    );
                }
            }
        }

        // Centroid, langkah 1 detik
        $weighted = 0.0;
        $total = 0.0;
        for ($z = 0; $z <= self::MAX_DURATION; $z++) {
            $membership = max(
                min(self::falling($z, 0, 10), $strength['mati']),
                min(self::trapezoid($z, 10, 50, 50, 90), $strength['pendek']),
                min(self::trapezoid($z, 70, 130, 130, 190), $strength['sedang']),
                min(self::rising($z, 170, 222), $strength['lama']),
            );
            $weighted += $z * $membership;
            $total += $membership;
        }

        $result = $total > 0 ? $weighted / $total : 0.0;

        return $result < 10 ? 0.0 : $result;
    }

    private static function falling(float $x, float $a, float $b): float
    {
        return max(0.0, min(1.0, ($b - $x) / ($b - $a)));
    }

    private static function rising(float $x, float $a, float $b): float
    {
        return max(0.0, min(1.0, ($x - $a) / ($b - $a)));
    }

    /** Segitiga = trapesium dengan $b = $c */
    private static function trapezoid(float $x, float $a, float $b, float $c, float $d): float
    {
        return min(self::rising($x, $a, $b), self::falling($x, $c, $d));
    }
}

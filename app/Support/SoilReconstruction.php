<?php

namespace App\Support;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Perkiraan kelembaban tanah dari catatan alat: valve ON/OFF, suhu, dan cahaya.
 * Hasilnya BUKAN data ukur: dipakai `nursery:rekonstruksi-riwayat` untuk periode sensor tanah
 * rusak, dan barisnya selalu ditandai data_source = rekonstruksi.
 *
 * Selama valve tercatat ON tanah naik sesuai volume air, selebihnya turun kembali ke nilai dasar
 * dengan kecepatan sesuai cahaya. Durasi fuzzy dihitung ulang dari hasilnya, yaitu durasi yang
 * seharusnya keluar, bukan lama valve yang terjadi.
 *
 * Baris dimasukkan berurutan waktu lewat step(). Semua waktu berupa Unix timestamp.
 */
final class SoilReconstruction
{
    /** Kalibrasi moisture analyzer: 1 mL air menaikkan 200 g tanah sebesar ini (poin %) */
    private const POINTS_PER_ML = 1.11;
    private const SAMPLE_GRAMS = 200;

    /** Rata-rata pengujian debit Config2, 60 detik (mL/detik per titik) */
    public const FLOW = 1.08;

    /** Asumsi: variasi nilai, simpangan (poin %) dan lama korelasi (detik) */
    private const VARIATION = 0.8;
    private const VARIATION_SECONDS = 600;

    /** Batas terik / redup = batas himpunan cahaya fuzzy (lux) */
    private const LUX_BRIGHT = 65000;
    private const LUX_DIM = 5000;

    /** e^-3: setelah satu masa pengeringan, sisa kenaikan ±5% */
    public const DECAY = 3.0;

    private ?int $time = null;
    private ?float $light = null;
    private Randomizer $random;

    /** @var array<int, array{excess: float, noise: float, on: bool, fuzzy: ?float}> */
    private array $zones = [];

    /**
     * @param  int[]  $zoneIds
     * @param  \Closure(int, int): float  $baseline  (zona, waktu) => kelembaban dasar (%)
     * @param  float  $pointsPerSecond  kenaikan tanah per detik valve ON, lihat pointsPerSecond()
     * @param  int  $dryBright  asumsi lama kembali kering saat terik (detik)
     * @param  int  $dryDim  asumsi lama kembali kering saat redup (detik)
     * @param  int  $maxValveGap  selisih antar baris yang masih dihitung sebagai valve ON (detik)
     */
    public function __construct(
        array $zoneIds,
        private readonly \Closure $baseline,
        private readonly float $pointsPerSecond,
        private readonly int $dryBright = 2 * 3600,
        private readonly int $dryDim = 24 * 3600,
        private readonly int $maxValveGap = 120,
        private readonly float $variation = self::VARIATION,
        int $seed = 1,
    ) {
        $this->random = new Randomizer(new Mt19937($seed));   // data yang sama selalu memberi hasil yang sama
        foreach ($zoneIds as $zone) {
            $this->zones[$zone] = ['excess' => 0.0, 'noise' => 0.0, 'on' => false, 'fuzzy' => null];
        }
    }

    /** Kenaikan tanah (poin %) per detik siram. Menganggap air meresap merata dan tidak terbuang. */
    public static function pointsPerSecond(float $soilKg, float $flow = self::FLOW): float
    {
        return self::POINTS_PER_ML * self::SAMPLE_GRAMS / ($soilKg * 1000) * $flow;
    }

    /**
     * Proses satu baris riwayat.
     *
     * @param  array<int, bool>  $valves  zona => valve tercatat ON pada baris ini
     * @return array<int, array{soil_moisture: float, fuzzy_duration: ?float}> fuzzy null = belum pernah bisa dihitung
     */
    public function step(int $time, ?float $temperature, ?float $light, array $valves): array
    {
        $elapsed = $this->time === null ? 0 : max(0, $time - $this->time);
        $dry = (self::drySeconds($this->light ?? $light, $this->dryBright, $this->dryDim)
            + self::drySeconds($light, $this->dryBright, $this->dryDim)) / 2;
        $keep = exp(-$elapsed / self::VARIATION_SECONDS);

        $values = [];
        foreach ($this->zones as $id => &$zone) {
            $base = ($this->baseline)($id, $time);
            $watered = $zone['on'] ? min($elapsed, $this->maxValveGap) : 0;

            $zone['excess'] += $watered * $this->pointsPerSecond;
            $zone['excess'] = min($zone['excess'], max(0.0, 100 - $base));
            $zone['excess'] *= exp(-self::DECAY * ($elapsed - $watered) / $dry);
            $zone['noise'] = $zone['noise'] * $keep + $this->gaussian() * $this->variation * sqrt(1 - $keep ** 2);
            $zone['on'] = $valves[$id] ?? false;

            $soil = round(max(0.0, min(100.0, $base + $zone['excess'] + $zone['noise'])), 1);
            if ($temperature !== null && $light !== null) {
                $zone['fuzzy'] = round(FuzzyMamdani::duration($soil, $temperature, $light), 1);
            }
            $values[$id] = ['soil_moisture' => $soil, 'fuzzy_duration' => $zone['fuzzy']];
        }
        unset($zone);

        $this->time = $time;
        $this->light = $light;

        return $values;
    }

    /** Lama pengeringan (detik) pada cahaya tertentu; cahaya tidak terbaca dianggap redup */
    public static function drySeconds(?float $light, float $dryBright, float $dryDim): float
    {
        $bright = max(0.0, min(1.0, (($light ?? 0) - self::LUX_DIM) / (self::LUX_BRIGHT - self::LUX_DIM)));

        return $dryDim - $bright * ($dryDim - $dryBright);
    }

    /** Bilangan acak normal baku (Box-Muller) */
    private function gaussian(): float
    {
        return sqrt(-2 * log(1 - $this->random->nextFloat())) * cos(2 * M_PI * $this->random->nextFloat());
    }
}

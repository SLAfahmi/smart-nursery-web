<?php

namespace App\Support;

/**
 * Menghitung angka untuk SoilReconstruction dari data tanah yang BENAR (satu zona):
 * kenaikan per siram, laju kering, dan nilai dasar. Tidak mengakses database.
 *
 * Baris: ['time' => Unix timestamp, 'light' => ?float, 'soil' => ?float, 'on' => bool], urut waktu.
 */
final class SoilCalibration
{
    /** Siraman dengan jeda lebih pendek dari ini dihitung sebagai satu siraman (detik) */
    private const MERGE = 600;

    /** Nilai sebelum siram: median selama ini sebelum valve ON (detik) */
    private const BEFORE = 900;

    /** Nilai sesudah siram: median antara dua batas ini setelah valve OFF (detik), setelah air meresap */
    private const AFTER = [600, 1800];

    /** Baris minimal untuk satu median */
    private const MIN_ROWS = 3;

    /** Siraman terukur minimal supaya kenaikan per detik boleh dipakai */
    public const MIN_WATERINGS = 3;

    private const DAY = 86400;

    /** Pilihan yang dicoba: lama kering (jam) dan nilai dasar (%) */
    private const DRY_HOURS = [2, 4, 8, 12, 24, 48, 72, 120, 240, 480];
    private const BASE_STEP = 2.5;

    /** Kombinasi dengan selisih sampai 10% di atas yang terbaik dianggap sama baiknya */
    private const NEAR_BEST = 1.1;

    /**
     * @param  array<int, array{time: int, light: ?float, soil: ?float, on: bool}>  $rows
     * @param  int  $maxValveGap  lihat ZoneLog::maxValveGap()
     */
    public function __construct(private readonly array $rows, private readonly int $maxValveGap = 120)
    {
    }

    /**
     * rise = nilai sesudah - sebelum; jump = nilai saat valve ON - sebelum. Jump besar tanpa rise
     * berarti sensor masih terganggu listrik, bukan tanahnya yang basah.
     *
     * @return array<int, array{start: int, end: int, seconds: int, rise: ?float, jump: ?float}>
     */
    public function waterings(): array
    {
        $events = [];
        foreach ($this->rows as $i => $row) {
            if (!$row['on']) {
                continue;
            }
            $seconds = isset($this->rows[$i + 1]) ? min($this->rows[$i + 1]['time'] - $row['time'], $this->maxValveGap) : 0;
            $last = array_key_last($events);
            if ($last === null || $row['time'] - $events[$last]['end'] > self::MERGE) {
                $events[] = ['start' => $row['time'], 'end' => $row['time'], 'seconds' => 0];
                $last = array_key_last($events);
            }
            $events[$last]['end'] = $row['time'] + $seconds;
            $events[$last]['seconds'] += $seconds;
        }

        foreach ($events as $i => &$event) {
            $previousEnd = $i > 0 ? $events[$i - 1]['end'] : PHP_INT_MIN;
            $nextStart = $events[$i + 1]['start'] ?? PHP_INT_MAX;
            $before = $this->median(max($event['start'] - self::BEFORE, $previousEnd), $event['start'] - 1);
            $after = $this->median($event['end'] + self::AFTER[0], min($event['end'] + self::AFTER[1], $nextStart - 1));
            $during = $this->median($event['start'], $event['end'], true, 1);
            $event['rise'] = $before === null || $after === null ? null : $after - $before;
            $event['jump'] = $before === null || $during === null ? null : $during - $before;
        }

        return $events;
    }

    /** Median kenaikan (poin % per detik siram); null jika siraman terukur belum cukup */
    public function risePerSecond(): ?float
    {
        $rates = [];
        foreach ($this->waterings() as $event) {
            if ($event['rise'] !== null && $event['seconds'] > 0) {
                $rates[] = $event['rise'] / $event['seconds'];
            }
        }

        return count($rates) >= self::MIN_WATERINGS ? self::medianOf($rates) : null;
    }

    /**
     * Penurunan tanah per 24 jam tanpa siram (poin %). Dibandingkan pada jam yang sama supaya
     * naik-turun harian sensor karena panas tidak ikut terhitung. Null jika tidak ada 24 jam tanpa siram.
     */
    public function dropPerDay(): ?float
    {
        $watered = 0;
        $points = [];
        foreach ($this->rows as $row) {
            $watered += $row['on'] ? 1 : 0;
            if ($this->usable($row)) {
                $points[] = [$row['time'], $row['soil'], $watered];
            }
        }

        $drops = [];
        $j = 0;
        foreach ($points as [$time, $soil, $count]) {
            while (isset($points[$j]) && $points[$j][0] < $time + self::DAY) {
                $j++;
            }
            if (!isset($points[$j])) {
                break;
            }
            if ($points[$j][0] - $time - self::DAY <= $this->maxValveGap && $points[$j][2] === $count) {
                $drops[] = $soil - $points[$j][1];
            }
        }

        return $drops ? self::medianOf($drops) : null;
    }

    /**
     * Cari nilai dasar dan lama kering yang paling cocok. Rumusnya sama dengan SoilReconstruction
     * (tanpa batas 100% dan tanpa variasi acak), mulai dari nilai tanah terukur pertama.
     *
     * @param  float  $rise  kenaikan (poin % per detik siram)
     * @param  ?array{0: float, 1: float}  $dryHours  kunci lama kering [terik, redup]; null = dicari
     * @return ?array{error: float, base: float, dry: array{0: float, 1: float}, baseRange: array{0: float, 1: float}, dimRange: array{0: float, 1: float}}
     */
    public function fit(float $rise, ?array $dryHours = null): ?array
    {
        $first = null;
        $start = [];
        foreach ($this->rows as $i => $row) {
            if ($this->usable($row)) {
                $first ??= $i;
                $start[] = $row['soil'];
                if (count($start) === 10) {
                    break;
                }
            }
        }
        if ($first === null) {
            return null;
        }
        $start = self::medianOf($start);

        $pairs = $dryHours ? [$dryHours] : [];
        if (!$dryHours) {
            foreach (self::DRY_HOURS as $dim) {
                foreach (self::DRY_HOURS as $bright) {
                    if ($bright <= $dim) {
                        $pairs[] = [$bright, $dim];
                    }
                }
            }
        }

        $results = [];
        foreach ($pairs as $dry) {
            [$left, $water, $soil] = $this->curves($first, $dry);
            for ($base = 0.0; $base <= $start; $base += self::BASE_STEP) {
                $sum = 0.0;
                foreach ($soil as $i => $measured) {
                    $sum += ($base + ($start - $base) * $left[$i] + $rise * $water[$i] - $measured) ** 2;
                }
                $results[] = ['error' => sqrt($sum / count($soil)), 'base' => $base, 'dry' => $dry];
            }
        }

        usort($results, fn ($a, $b) => $a['error'] <=> $b['error']);
        $near = array_filter($results, fn ($r) => $r['error'] <= $results[0]['error'] * self::NEAR_BEST);
        $dims = array_map(fn ($r) => $r['dry'][1], $near);
        $bases = array_column($near, 'base');

        return $results[0] + ['baseRange' => [min($bases), max($bases)], 'dimRange' => [min($dims), max($dims)]];
    }

    /** @return array{0: float[], 1: float[], 2: float[]} sisa kenaikan awal, detik siram yang tersisa, tanah terukur */
    private function curves(int $first, array $dryHours): array
    {
        [$bright, $dim] = [$dryHours[0] * 3600, $dryHours[1] * 3600];
        $left = 1.0;
        $water = 0.0;
        $curves = [[], [], []];
        for ($i = $first, $n = count($this->rows); $i < $n; $i++) {
            $row = $this->rows[$i];
            if ($i > $first) {
                $previous = $this->rows[$i - 1];
                $elapsed = max(0, $row['time'] - $previous['time']);
                $watered = $previous['on'] ? min($elapsed, $this->maxValveGap) : 0;
                $dry = (SoilReconstruction::drySeconds($previous['light'] ?? $row['light'], $bright, $dim)
                    + SoilReconstruction::drySeconds($row['light'], $bright, $dim)) / 2;
                $keep = exp(-SoilReconstruction::DECAY * ($elapsed - $watered) / $dry);
                $left *= $keep;
                $water = ($water + $watered) * $keep;
            }
            if ($this->usable($row)) {
                $curves[0][] = $left;
                $curves[1][] = $water;
                $curves[2][] = $row['soil'];
            }
        }

        return $curves;
    }

    /** Nilai 0 berarti sensor tidak terbaca; saat valve ON pembacaan bisa terganggu listrik */
    private function usable(array $row): bool
    {
        return !$row['on'] && $row['soil'] !== null && $row['soil'] > 0;
    }

    private function median(int $from, int $to, bool $on = false, int $minimum = self::MIN_ROWS): ?float
    {
        $values = [];
        foreach ($this->rows as $row) {
            if ($row['time'] >= $from && $row['time'] <= $to && $row['on'] === $on && $row['soil'] > 0) {
                $values[] = $row['soil'];
            }
        }

        return count($values) >= $minimum ? self::medianOf($values) : null;
    }

    /** @param  float[]  $values */
    public static function medianOf(array $values): float
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}

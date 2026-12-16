<?php

namespace Tests\Unit;

use App\Support\FuzzyMamdani;
use App\Support\SoilReconstruction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SoilReconstructionTest extends TestCase
{
    /** Nilai acuan dihitung dari src/fuzzy_logic.cpp firmware */
    public static function firmwareDurations(): array
    {
        return [
            [20, 33, 40000, 202.9521],
            [22, 28, 3000, 130.0],
            [0, 25, 60000, 155.2742],
            [38, 29, 20000, 115.4246],
            [47, 31, 50000, 98.8303],
            [58, 27, 12000, 44.0976],
            [70, 34, 65000, 0.0],
            [25, 23, 1000, 130.0],
            [44.9, 30.5, 24000, 76.1097],
        ];
    }

    #[DataProvider('firmwareDurations')]
    public function test_fuzzy_matches_firmware(float $soil, float $temperature, float $light, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, FuzzyMamdani::duration($soil, $temperature, $light), 0.001);
    }

    private function model(float $variation = 0): SoilReconstruction
    {
        return new SoilReconstruction([1], fn () => 20.0, SoilReconstruction::pointsPerSecond(1.5), variation: $variation);
    }

    /** Valve ON selama 120 detik pertama. @return array<int, array> detik => nilai zona 1 */
    private function waterOnce(SoilReconstruction $model, int $seconds, float $light): array
    {
        $rows = [];
        for ($t = 0; $t <= $seconds; $t += 60) {
            $rows[$t] = $model->step($t, 33, $light, [1 => $t < 120])[1];
        }

        return $rows;
    }

    public function test_gain_follows_water_volume_and_soil_weight(): void
    {
        // 130 detik x 1,08 mL x 1,11 poin per mL pada 200 g
        $this->assertEqualsWithDelta(31.2, 130 * SoilReconstruction::pointsPerSecond(1), 0.1);
        $this->assertEqualsWithDelta(20.8, 130 * SoilReconstruction::pointsPerSecond(1.5), 0.1);
    }

    public function test_recorded_valve_raises_soil_then_it_dries_by_light(): void
    {
        $gain = 120 * SoilReconstruction::pointsPerSecond(1.5);

        foreach ([65000 => 2, 3000 => 24] as $light => $hours) {
            $rows = $this->waterOnce($this->model(), 120 + $hours * 3600, $light);
            $this->assertSame(20.0, $rows[0]['soil_moisture']);
            $this->assertEqualsWithDelta(20 + $gain, $rows[120]['soil_moisture'], 0.1);
            $this->assertEqualsWithDelta(20 + $gain * exp(-3), $rows[120 + $hours * 3600]['soil_moisture'], 0.1);
        }
    }

    public function test_fuzzy_is_recalculated_from_new_soil(): void
    {
        $rows = $this->waterOnce($this->model(), 120, 40000);

        $this->assertEqualsWithDelta(FuzzyMamdani::duration($rows[120]['soil_moisture'], 33, 40000), $rows[120]['fuzzy_duration'], 0.1);
        $this->assertNotEquals($rows[0]['fuzzy_duration'], $rows[120]['fuzzy_duration']);
        $this->assertNull($this->model()->step(0, null, 40000, [])[1]['fuzzy_duration']);
    }

    public function test_offline_gap_is_not_counted_as_watering(): void
    {
        $model = $this->model();
        $model->step(0, 33, 3000, [1 => true]);
        $soil = $model->step(3600, 33, 3000, [1 => false])[1]['soil_moisture'];

        $this->assertLessThanOrEqual(20 + 120 * SoilReconstruction::pointsPerSecond(1.5), $soil);
    }

    public function test_soil_never_exceeds_100(): void
    {
        $model = $this->model();
        for ($t = 0; $t <= 7200; $t += 60) {
            $soil = $model->step($t, 33, 3000, [1 => true])[1]['soil_moisture'];
        }
        $this->assertLessThanOrEqual(100, $soil);
        $this->assertGreaterThan(95, $soil);
    }

    public function test_variation_is_small_and_repeatable(): void
    {
        $run = function () {
            $model = $this->model(0.8);

            return array_map(fn ($i) => $model->step($i * 60, 33, 50000, [])[1]['soil_moisture'], range(0, 60));
        };

        $this->assertSame($run(), $run());
        $this->assertGreaterThan(1, count(array_unique($run())));
        $this->assertLessThan(5, max(array_map(fn ($v) => abs($v - 20), $run())));
    }
}

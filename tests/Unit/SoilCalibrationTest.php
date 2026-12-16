<?php

namespace Tests\Unit;

use App\Support\SoilCalibration;
use App\Support\SoilReconstruction;
use PHPUnit\Framework\TestCase;

class SoilCalibrationTest extends TestCase
{
    /** Data buatan model: dasar 40%, naik 0,1 poin/detik, kering 24/72 jam, siram 2 menit tiap $every jam */
    private function rows(int $days, int $every, float $jump = 0): array
    {
        $model = new SoilReconstruction([1], fn () => 40.0, 0.1, 24 * 3600, 72 * 3600, variation: 0);
        $rows = [];
        for ($t = 0; $t < $days * 86400; $t += 60) {
            $light = $t % 86400 >= 36000 && $t % 86400 < 50400 ? 50000.0 : 0.0;
            $on = $every > 0 && $t % ($every * 3600) >= 3600 && $t % ($every * 3600) < 3720;
            $soil = $model->step($t, null, $light, [1 => $on])[1]['soil_moisture'];
            $rows[] = ['time' => $t, 'light' => $light, 'soil' => $soil + ($on ? $jump : 0), 'on' => $on];
        }

        return $rows;
    }

    public function test_finds_the_numbers_behind_the_data(): void
    {
        $calibration = new SoilCalibration($this->rows(5, 6));

        $this->assertCount(20, $calibration->waterings());
        $this->assertSame(120, $calibration->waterings()[0]['seconds']);
        $this->assertEqualsWithDelta(0.1, $calibration->risePerSecond(), 0.01);

        $fit = $calibration->fit(0.1);
        $this->assertSame(40.0, $fit['base']);
        $this->assertEquals([24, 72], $fit['dry']);
        $this->assertLessThan(0.1, $fit['error']);
        $this->assertGreaterThan($fit['error'], $calibration->fit(0.1, [2, 24])['error']);
    }

    public function test_electrical_jump_is_not_counted_as_rise(): void
    {
        $rows = array_map(fn ($r) => ['soil' => $r['on'] ? 45.0 : 25.0] + $r, $this->rows(2, 6));
        $calibration = new SoilCalibration($rows);

        $this->assertSame(20.0, $calibration->waterings()[1]['jump']);
        $this->assertSame(0.0, $calibration->risePerSecond());
    }

    public function test_drop_per_day_needs_24_hours_without_watering(): void
    {
        $rows = [];
        for ($t = 0; $t <= 2 * 86400; $t += 60) {
            // Turun 2 poin per hari, ditambah naik-turun harian sensor
            $rows[] = ['time' => $t, 'light' => 0.0, 'soil' => 60 - 2 * $t / 86400 + 5 * sin(2 * M_PI * $t / 86400), 'on' => false];
        }

        $this->assertEqualsWithDelta(2, (new SoilCalibration($rows))->dropPerDay(), 0.01);
        $this->assertNull((new SoilCalibration($this->rows(3, 6)))->dropPerDay());
    }

    public function test_too_little_or_empty_data_gives_no_numbers(): void
    {
        $this->assertNull((new SoilCalibration($this->rows(1, 12)))->risePerSecond());
        $empty = new SoilCalibration([['time' => 0, 'light' => null, 'soil' => null, 'on' => false], ['time' => 60, 'light' => 1.0, 'soil' => 0.0, 'on' => false]]);
        $this->assertNull($empty->fit(0.1));
        $this->assertNull($empty->dropPerDay());
        $this->assertSame([], $empty->waterings());
    }
}

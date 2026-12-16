<?php

namespace Tests\Feature;

use App\Models\SensorLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** `nursery:ukur-tanah`: menghitung angka dari data yang benar tanpa mengubah database. */
class MeasureSoilTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_numbers_and_changes_nothing(): void
    {
        for ($minute = 0; $minute < 1440; $minute += 10) {
            $log = SensorLog::create([
                'light_level' => 0, 'system_mode' => 0, 'relay_main' => false, 'is_offline_data' => false,
                'recorded_at' => Carbon::parse('2026-12-03')->addMinutes($minute),
            ]);
            $log->zoneLogs()->create(['zone_id' => 1, 'soil_moisture' => 60, 'fuzzy_duration' => 0, 'relay_status' => false]);
        }
        $before = DB::table('zone_logs')->orderBy('id')->get()->toJson();

        $this->artisan('nursery:ukur-tanah', ['--rentang' => ['2026-12-03,2026-12-03'], '--zona' => '1,2'])
            ->expectsOutputToContain('belum cukup')
            ->expectsOutputToContain('tidak ada data')
            ->expectsOutputToContain('Database tidak diubah')
            ->assertSuccessful();

        $this->assertSame($before, DB::table('zone_logs')->orderBy('id')->get()->toJson());
    }

    public function test_rejects_missing_or_invalid_range(): void
    {
        $this->artisan('nursery:ukur-tanah')->assertFailed();
        $this->artisan('nursery:ukur-tanah', ['--rentang' => ['2026-12-03']])->assertFailed();
        $this->artisan('nursery:ukur-tanah', ['--rentang' => ['2026-12-03,ngawur']])->assertFailed();
    }
}

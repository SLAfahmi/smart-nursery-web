<?php

namespace Tests\Feature;

use App\Models\SensorLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `nursery:rekonstruksi-riwayat`: periode sensor rusak diganti, data asli diarsipkan dan bisa dipulihkan.
 */
class ReconstructHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const APPLY = [
        '--dari' => '2026-11-20', '--sampai' => '2026-11-23 12:00:00',
        '--kecuali' => ['2026-11-22 00:00:00,2026-11-22 23:59:59'], '--terapkan' => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['nursery.zones' => 5, 'nursery.history_interval' => 600]);
        $this->travelTo(Carbon::parse('2026-11-24 14:30:00'));

        // 20/11 rusak, 21/11 kosong, 22/11 DHT22 dilepas (asli benar), 23/11 rusak lalu diperbaiki 12:00
        $this->storeDay('2026-11-20', 22.0, 31.0);
        $this->storeDay('2026-11-22', 70.0, null);
        $this->storeDay('2026-11-23', 22.0, 31.0);
    }

    private function storeDay(string $day, float $soil, ?float $temperature): void
    {
        for ($minute = 0; $minute < 1440; $minute += 10) {
            $log = SensorLog::create([
                'temperature' => $temperature, 'humidity' => $temperature === null ? null : 70, 'light_level' => 40000,
                'system_mode' => 0, 'relay_main' => false, 'is_offline_data' => false,
                'recorded_at' => Carbon::parse($day)->addMinutes($minute),
            ]);
            foreach ([1 => $soil, 2 => $soil, 3 => $soil, 4 => null, 5 => 0.0] as $zone => $value) {
                $log->zoneLogs()->create([
                    'zone_id' => $zone, 'soil_moisture' => $value, 'fuzzy_duration' => 200,
                    // Valve tercatat ON jam 08:00 - 08:10
                    'relay_status' => $zone <= 3 && $temperature !== null && $minute === 480,
                ]);
            }
        }
    }

    private function dump(): array
    {
        return [
            DB::table('sensor_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('zone_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    private function soil(string $from, string $to, array $zones = [1, 2, 3])
    {
        return DB::table('zone_logs')->join('sensor_logs', 'sensor_logs.id', '=', 'sensor_log_id')
            ->whereBetween('recorded_at', [$from, $to])->whereIn('zone_id', $zones)->pluck('soil_moisture');
    }

    public function test_check_mode_changes_nothing(): void
    {
        $before = $this->dump();

        $this->artisan('nursery:rekonstruksi-riwayat', ['--terapkan' => false] + self::APPLY)
            ->expectsOutputToContain('database tidak diubah')->assertSuccessful();

        $this->assertSame($before, $this->dump());
        $this->assertDatabaseCount('sensor_logs_asli', 0);
    }

    public function test_apply_replaces_only_the_faulty_period(): void
    {
        $this->artisan('nursery:rekonstruksi-riwayat', self::APPLY)->assertSuccessful();

        // Periode rusak: tanah naik karena penyiraman, suhu & cahaya tetap
        $this->assertGreaterThan(50, $this->soil('2026-11-20 00:00:00', '2026-11-20 23:59:59')->max());
        $this->assertSame([31.0], DB::table('sensor_logs')->where('recorded_at', 'like', '2026-11-20%')->distinct()->pluck('temperature')->map(fn ($v) => (float) $v)->all());

        // Valve yang tercatat tidak diubah, tanah naik setelahnya
        $valves = DB::table('zone_logs')->join('sensor_logs', 'sensor_logs.id', '=', 'sensor_log_id')->where('relay_status', true);
        $this->assertSame(['2026-11-20 08:00:00'], (clone $valves)->where('recorded_at', 'like', '2026-11-20%')->distinct()->pluck('recorded_at')->all());
        $this->assertLessThan(30, $this->soil('2026-11-20 07:50:00', '2026-11-20 07:50:00')->max());
        $this->assertGreaterThan(50, $this->soil('2026-11-20 08:10:00', '2026-11-20 08:10:00')->min());

        // Hari kosong = salinan hari terdekat, termasuk valve-nya
        $this->assertSame(144, DB::table('sensor_logs')->where('recorded_at', 'like', '2026-11-21%')->count());
        $this->assertSame(3, (clone $valves)->where('recorded_at', '2026-11-21 08:00:00')->count());

        // Rentang --kecuali dan data setelah perbaikan tidak berubah
        $this->assertSame([70.0], $this->soil('2026-11-22 00:00:00', '2026-11-22 23:59:59')->map(fn ($v) => (float) $v)->unique()->values()->all());
        $this->assertSame([22.0], $this->soil('2026-11-23 12:00:01', '2026-11-23 23:59:59')->map(fn ($v) => (float) $v)->unique()->values()->all());
        $this->assertSame(0, DB::table('sensor_logs')->where('data_source', 'rekonstruksi')
            ->where(fn ($q) => $q->where('recorded_at', 'like', '2026-11-22%')->orWhere('recorded_at', '>', '2026-11-23 12:00:00'))->count());

        // Zona 4 dan 5 tidak diubah
        $this->assertSame([0.0], $this->soil('2026-11-20 00:00:00', '2026-11-23 23:59:59', [4, 5])->filter(fn ($v) => $v !== null)->map(fn ($v) => (float) $v)->unique()->values()->all());

        $this->artisan('nursery:rekonstruksi-riwayat', self::APPLY)
            ->expectsOutputToContain('sudah direkonstruksi')->assertFailed();
    }

    public function test_base_and_rise_can_be_set(): void
    {
        $this->artisan('nursery:rekonstruksi-riwayat', ['--dasar' => '60,50,70', '--naik' => '0.01'] + self::APPLY)->assertSuccessful();

        foreach ([1 => 60, 2 => 50, 3 => 70] as $zone => $base) {
            $this->assertEqualsWithDelta($base, $this->soil('2026-11-20 00:00:00', '2026-11-21 23:59:59', [$zone])->avg(), 2);
        }
        $this->artisan('nursery:rekonstruksi-riwayat', ['--batalkan' => true])->assertSuccessful();
        $this->artisan('nursery:rekonstruksi-riwayat', ['--dasar' => '60,50'] + self::APPLY)->assertFailed();
        $this->artisan('nursery:rekonstruksi-riwayat', ['--naik' => '0'] + self::APPLY)->assertFailed();
    }

    public function test_cancel_restores_original_rows_exactly(): void
    {
        $before = $this->dump();
        $this->artisan('nursery:rekonstruksi-riwayat', self::APPLY)->assertSuccessful();
        $this->assertNotEquals($before, $this->dump());

        $this->artisan('nursery:rekonstruksi-riwayat', ['--batalkan' => true])->assertSuccessful();

        $this->assertEquals($before, $this->dump());
        $this->assertDatabaseCount('sensor_logs_asli', 0);
        $this->assertDatabaseCount('zone_logs_asli', 0);
        $this->artisan('nursery:rekonstruksi-riwayat', ['--batalkan' => true])->assertFailed();
    }

    public function test_missing_climate_is_copied_only_when_asked(): void
    {
        $before = $this->dump();
        $dhtOff = fn () => DB::table('sensor_logs')->where('recorded_at', 'like', '2026-11-22%');

        $this->artisan('nursery:rekonstruksi-riwayat', self::APPLY)->assertSuccessful();
        $this->assertSame(144, $dhtOff()->whereNull('temperature')->where('data_source', 'alat')->count());
        $this->artisan('nursery:rekonstruksi-riwayat', ['--batalkan' => true])->assertSuccessful();

        $this->artisan('nursery:rekonstruksi-riwayat', ['--isi-suhu' => true] + self::APPLY)
            ->expectsOutputToContain('144 baris')->assertSuccessful();

        $this->assertSame(144, $dhtOff()->where('temperature', 31)->where('humidity', 70)->where('data_source', 'salin-suhu')->count());
        $this->assertSame([70.0], $this->soil('2026-11-22 00:00:00', '2026-11-22 23:59:59')->map(fn ($v) => (float) $v)->unique()->values()->all());

        // Tetap diberi keterangan di Statistik dan kolom Sumber kosong di export
        $this->actingAs(User::factory()->create())->getJson('/api/statistics?range=7d')
            ->assertJsonPath('climate_copied_periods', ['22/11'])
            ->assertJsonPath('reconstructed_periods', ['20/11–21/11', '23/11']);
        $this->assertStringNotContainsString('Live', $this->get('/api/export-csv?date=2026-11-22')->streamedContent());

        $this->artisan('nursery:rekonstruksi-riwayat', ['--batalkan' => true])->assertSuccessful();
        $this->assertEquals($before, $this->dump());
    }

    public function test_apply_requires_end_and_known_dht_gap(): void
    {
        $this->artisan('nursery:rekonstruksi-riwayat', ['--terapkan' => true])->assertFailed();
        $this->artisan('nursery:rekonstruksi-riwayat', ['--kecuali' => []] + self::APPLY)
            ->expectsOutputToContain('--kecuali')->assertFailed();
        $this->artisan('nursery:rekonstruksi-riwayat', ['--kecuali' => ['2026-11-22']] + self::APPLY)->assertFailed();
        $this->assertDatabaseCount('sensor_logs_asli', 0);
    }

    public function test_statistics_and_exports_identify_reconstructed_rows(): void
    {
        $user = User::factory()->create();
        $stats = fn () => $this->actingAs($user)->getJson('/api/statistics?range=7d')->assertOk();
        $stats()->assertJsonPath('reconstructed_periods', []);

        $this->artisan('nursery:rekonstruksi-riwayat', self::APPLY)->assertSuccessful();

        $data = $stats()->assertJsonPath('reconstructed_periods', ['20/11–21/11', '23/11'])
            ->assertJsonPath('day_copied_periods', ['21/11'])->json();
        $this->assertGreaterThan(0, $data['irrigation'][0]['count']);

        $sources = function (string $date) {
            $csv = $this->get("/api/export-csv?date={$date}")->assertOk()->streamedContent();
            $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), array_slice(explode("\n", trim($csv)), 1));

            return array_values(array_unique(array_map(fn ($row) => end($row), $rows)));
        };
        $this->assertSame([''], $sources('2026-11-20'));
        $this->assertSame(['Live'], $sources('2026-11-22'));
        $this->get('/api/export-xlsx?date=2026-11-20')->assertOk();
        $this->get('/dashboard')->assertOk()->assertSee('reconstruction-note');
    }
}

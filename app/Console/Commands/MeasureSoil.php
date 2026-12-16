<?php

namespace App\Console\Commands;

use App\Models\DeviceControl;
use App\Models\SensorLog;
use App\Models\ZoneLog;
use App\Support\SoilCalibration;
use App\Support\SoilReconstruction;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Hitung kenaikan per siram, laju kering, dan nilai dasar dari data tanah yang benar, lalu
 * bandingkan dengan rumus rekonstruksi. Hanya membaca database.
 */
class MeasureSoil extends Command
{
    protected $signature = 'nursery:ukur-tanah
        {--rentang=* : Rentang data tanah yang benar: "awal,akhir" (boleh berulang, dihitung terpisah)}
        {--zona=1,2,3 : Nomor zona}
        {--berat-tanah=1.5 : Berat tanah per polybag (kg) pada rumus pembanding}
        {--debit=1.08 : Debit air per titik (mL/detik) pada rumus pembanding}
        {--kering=2,24 : Lama kering pada rumus pembanding, dalam jam: "terik,redup"}';

    protected $description = 'Hitung angka rekonstruksi tanah dari data yang benar (hanya membaca)';

    public function handle(): int
    {
        $dry = array_map('floatval', explode(',', $this->option('kering')));
        $soilKg = (float) $this->option('berat-tanah');
        $flow = (float) $this->option('debit');
        $zones = array_values(array_unique(array_filter(array_map('intval', explode(',', $this->option('zona'))))));
        if (count($dry) !== 2 || min($dry) <= 0 || $soilKg <= 0 || $flow <= 0 || !$zones) {
            $this->error('Periksa --zona, --kering (mis. 2,24), --berat-tanah, dan --debit.');
            return self::FAILURE;
        }
        $formulaRise = SoilReconstruction::pointsPerSecond($soilKg, $flow);

        $ranges = [];
        foreach ($this->option('rentang') as $range) {
            $parts = array_map('trim', explode(',', $range));
            try {
                if (count($parts) !== 2 || in_array('', $parts, true)) {
                    throw new \InvalidArgumentException();
                }
                $end = Carbon::parse($parts[1]);
                $ranges[] = [Carbon::parse($parts[0]), strlen($parts[1]) === 10 ? $end->endOfDay() : $end];
            } catch (\InvalidArgumentException) {
                $this->error("--rentang harus \"awal,akhir\", bukan \"{$range}\"");
                return self::FAILURE;
            }
        }
        if (!$ranges) {
            $this->error('Isi --rentang="awal,akhir" dengan periode data tanah yang benar.');
            return self::FAILURE;
        }

        foreach ($ranges as [$from, $to]) {
            $this->info("{$from} s/d {$to}");
            $table = [];
            $missingRise = false;
            foreach ($zones as $zone) {
                $calibration = new SoilCalibration($this->rows($zone, $from, $to), ZoneLog::maxValveGap());
                $waterings = $calibration->waterings();
                $measured = array_filter($waterings, fn ($w) => $w['rise'] !== null);
                $jumps = array_filter(array_column($waterings, 'jump'), fn ($v) => $v !== null);
                $rise = $calibration->risePerSecond();
                $missingRise = $missingRise || $rise === null;
                $drop = $calibration->dropPerDay();
                $fit = $calibration->fit(max(0.0, $rise ?? 0.0));
                $formula = $calibration->fit($formulaRise, $dry);

                $table[] = $fit === null ? [$zone, 'tidak ada data', '', '', '', '', '', '', ''] : [
                    $zone,
                    count($measured) . ' / ' . count($waterings),
                    $jumps ? sprintf('%+.1f', SoilCalibration::medianOf($jumps)) : '-',
                    $rise === null ? 'belum cukup' : sprintf('%.3f', $rise),
                    $drop === null ? '-' : sprintf('%.1f', $drop),
                    sprintf('%.1f (%.1f-%.1f)', $fit['base'], ...$fit['baseRange']),
                    sprintf('%g / %g (%g-%g)', ...$fit['dry'], ...$fit['dimRange']),
                    sprintf('%.1f', $fit['error']),
                    sprintf('%.1f', $formula['error']),
                ];
            }
            $this->table([
                'Zona', 'Siram terukur / tercatat', 'Lonjakan saat ON', 'Naik per detik', 'Turun per 24 jam',
                'Nilai dasar (kisaran)', 'Kering terik / redup, jam (kisaran redup)', 'Selisih terbaik', 'Selisih rumus lama',
            ], $table);
            if ($missingRise) {
                $this->warn('Kenaikan per siram butuh minimal ' . SoilCalibration::MIN_WATERINGS . ' siraman terukur per zona; selama belum cukup dianggap 0.');
            }
        }
        $this->line(sprintf('Pembanding: naik %.3f poin per detik, kering %g / %g jam, nilai dasar dicarikan yang terbaik.', $formulaRise, ...$dry));
        $this->line('Selisih = rata-rata kesalahan (RMSE) dalam poin %. Kisaran lebar berarti datanya belum cukup untuk memastikan angka itu.');
        $this->info('Database tidak diubah.');

        return self::SUCCESS;
    }

    /** @return array<int, array{time: int, light: ?float, soil: ?float, on: bool}> tanpa baris hasil rekonstruksi */
    private function rows(int $zone, Carbon $from, Carbon $to): array
    {
        $rows = [];
        $query = DB::table('sensor_logs')->join('zone_logs', 'zone_logs.sensor_log_id', '=', 'sensor_logs.id')
            ->where('device_key', DeviceControl::DEVICE_KEY)->where('zone_id', $zone)
            ->whereNotIn('data_source', [SensorLog::SOURCE_RECONSTRUCTED, SensorLog::SOURCE_DAY_COPIED])
            ->whereBetween('recorded_at', [$from->toDateTimeString(), $to->toDateTimeString()])
            ->orderBy('recorded_at')->orderBy('sensor_logs.id')
            ->select('recorded_at', 'light_level', 'soil_moisture', 'relay_status');
        foreach ($query->cursor() as $row) {
            $rows[] = [
                'time' => strtotime($row->recorded_at),
                'light' => $row->light_level === null ? null : (float) $row->light_level,
                'soil' => $row->soil_moisture === null ? null : (float) $row->soil_moisture,
                'on' => (bool) $row->relay_status,
            ];
        }

        return $rows;
    }
}

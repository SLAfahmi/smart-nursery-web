<?php

namespace App\Console\Commands;

use App\Models\DeviceControl;
use App\Models\SensorLog;
use App\Models\ZoneLog;
use App\Support\SoilReconstruction;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Ganti kelembaban tanah dan durasi fuzzy pada periode sensor rusak dengan hasil model
 * (SoilReconstruction). Valve, suhu, dan cahaya yang tercatat tidak diubah. Hari tanpa data
 * diisi salinan hari terdekat. --isi-suhu juga mengisi suhu & kelembaban udara yang kosong pada
 * rentang --kecuali (DHT22 dilepas). Baris asli disalin dulu ke sensor_logs_asli / zone_logs_asli.
 */
class ReconstructHistory extends Command
{
    protected $signature = 'nursery:rekonstruksi-riwayat
        {--dari=2026-11-11 : Awal periode rusak}
        {--sampai= : Akhir periode rusak (wajib untuk --terapkan)}
        {--kecuali=* : Rentang data asli yang dipertahankan: "awal,akhir" (boleh berulang)}
        {--zona=1,2,3 : Nomor zona}
        {--berat-tanah=1.5 : Berat tanah per polybag (kg)}
        {--debit=1.08 : Debit air per titik (mL/detik)}
        {--dasar= : Kelembaban dasar per zona (%), urut seperti --zona, mis. 60,57.5,72.5 (bawaan: median harian tercatat)}
        {--naik= : Kenaikan tanah (poin % per detik siram), menggantikan --berat-tanah dan --debit}
        {--kering=2,24 : Lama tanah kembali kering dalam jam: "terik,redup"}
        {--isi-suhu : Isi suhu & kelembaban udara yang kosong pada rentang --kecuali dari hari terdekat}
        {--terapkan : Simpan ke database (tanpa ini hanya menampilkan hasil)}
        {--batalkan : Pulihkan data asli dari arsip}';

    protected $description = 'Rekonstruksi riwayat kelembaban tanah pada periode sensor rusak';

    private const CHUNK = 500;
    private const DATE = 'Y-m-d H:i:s';

    /** Suhu kosong minimal selama ini (detik) dilaporkan sebagai kemungkinan DHT22 dilepas */
    private const DHT_GAP = 3600;

    private const LOG_COLUMNS = ['id', 'device_key', 'temperature', 'humidity', 'light_level', 'system_mode', 'relay_main', 'is_offline_data', 'data_source', 'recorded_at', 'created_at', 'updated_at'];
    private const ZONE_COLUMNS = ['id', 'sensor_log_id', 'zone_id', 'soil_moisture', 'relay_status', 'state', 'fuzzy_duration', 'created_at', 'updated_at'];

    /** @var int[] */
    private array $zones = [];

    /** @var float[] jam pengeringan [terik, redup] */
    private array $dryHours = [];
    private float $pointsPerSecond = 0;

    /** @var array<int, float> zona => kelembaban dasar dari --dasar; kosong = median harian */
    private array $fixedBase = [];

    /** @var array<int, array<int, float>> zona => [timestamp tengah hari => median tanah tercatat] */
    private array $medians = [];

    public function handle(): int
    {
        if ($this->option('batalkan')) {
            return $this->restore();
        }

        $apply = (bool) $this->option('terapkan');
        if ($apply && !$this->option('sampai')) {
            $this->error('--terapkan wajib memakai --sampai (akhir data yang direkam saat DHT22 di 5V).');
            return self::FAILURE;
        }

        try {
            $from = Carbon::parse($this->option('dari'));
            $to = $this->parseEnd($this->option('sampai') ?: '2026-12-14');
            $segments = $this->segments($from, $to);
        } catch (\InvalidArgumentException $e) {
            $this->error('Tanggal tidak valid: ' . $e->getMessage());
            return self::FAILURE;
        }
        $this->dryHours = array_map('floatval', explode(',', $this->option('kering')));
        $soilKg = (float) $this->option('berat-tanah');
        $flow = (float) $this->option('debit');
        if (count($this->dryHours) !== 2 || min($this->dryHours) <= 0 || $soilKg <= 0 || $flow <= 0) {
            $this->error('--kering harus "terik,redup" dalam jam (mis. 2,24); --berat-tanah dan --debit lebih dari 0.');
            return self::FAILURE;
        }
        $this->pointsPerSecond = SoilReconstruction::pointsPerSecond($soilKg, $flow);
        if ($this->option('naik') !== null) {
            $this->pointsPerSecond = (float) $this->option('naik');
        }
        $this->zones = array_values(array_unique(array_filter(array_map('intval', explode(',', $this->option('zona'))))));
        $this->fixedBase = [];
        if ($this->option('dasar') !== null) {
            $base = array_map('floatval', explode(',', $this->option('dasar')));
            if (count($base) !== count($this->zones) || min($base) <= 0 || max($base) >= 100) {
                $this->error('--dasar harus berisi satu nilai (1-99) untuk tiap zona di --zona, mis. 60,57.5,72.5.');
                return self::FAILURE;
            }
            $this->fixedBase = array_combine($this->zones, $base);
        }
        if ($this->pointsPerSecond <= 0) {
            $this->error('--naik harus lebih dari 0.');
            return self::FAILURE;
        }

        if (!$segments || !$this->zones) {
            $this->error('Periode atau zona kosong.');
            return self::FAILURE;
        }
        if ($this->logs($from, $to)->where('data_source', '!=', SensorLog::SOURCE_DEVICE)->exists()) {
            $this->error('Periode ini sudah direkonstruksi. Jalankan --batalkan dulu jika ingin mengulang.');
            return self::FAILURE;
        }

        $gaps = $this->temperatureGaps($segments);
        foreach ($gaps as [$start, $end]) {
            $this->warn("Suhu kosong {$start} s/d {$end}: kemungkinan DHT22 dilepas, jadi data tanahnya benar.");
        }
        if ($gaps && $apply && !$this->option('kecuali')) {
            $this->error('Tentukan dulu rentang data asli yang dipertahankan dengan --kecuali="awal,akhir".');
            return self::FAILURE;
        }

        $this->loadMedians($segments);
        $this->zones = array_values(array_filter($this->zones, fn (int $zone) => !empty($this->medians[$zone])));
        if (!$this->zones) {
            $this->error('Tidak ada data tanah pada periode dan zona ini.');
            return self::FAILURE;
        }

        $donors = $this->donorDays($segments);

        $copied = 0;
        $run = function () use ($segments, $donors, $apply, $from, $to, &$copied): array {
            $report = [];
            foreach ($segments as $i => [$start, $end]) {
                if ($apply) {
                    $this->copyToArchive($this->logs($start, $end));
                }
                $this->processSegment($start, $end, $donors, $apply, $i + 1, $report);
            }
            if ($this->option('isi-suhu')) {
                $copied = $this->copyClimate($from, $to, $segments, $donors, $apply);
            }

            return $report;
        };
        $report = $apply ? DB::transaction($run) : $run();

        ksort($report);
        $this->table(
            ['Tanggal', 'Tanah lama (%)', 'Tanah baru (%)', 'Puncak baru (%)', 'Siram tercatat', 'Catatan'],
            array_map(fn (string $day, array $r) => [
                $day,
                $r['oldCount'] ? round($r['oldSum'] / $r['oldCount'], 1) : '-',
                $r['count'] ? round($r['sum'] / $r['count'], 1) : '-',
                $r['max'],
                $r['starts'] . ' kali',
                $r['filledFrom'] ? "hari kosong, disalin dari {$r['filledFrom']}" : '',
            ], array_keys($report), $report),
        );
        if ($this->option('isi-suhu')) {
            $this->line("Suhu & kelembaban udara yang disalin dari hari terdekat: {$copied} baris.");
        }
        $this->info($apply
            ? 'Selesai. Data asli ada di sensor_logs_asli dan zone_logs_asli; kembalikan dengan --batalkan.'
            : 'Mode cek: database tidak diubah. Tambahkan --terapkan untuk menyimpan.');

        return self::SUCCESS;
    }

    /** Tanggal tanpa jam berarti sampai akhir hari itu */
    private function parseEnd(string $value): Carbon
    {
        $date = Carbon::parse($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) ? $date->endOfDay()->startOfSecond() : $date;
    }

    /** @return array<int, array{0: Carbon, 1: Carbon}> periode rusak tanpa rentang --kecuali */
    private function segments(Carbon $from, Carbon $to): array
    {
        $keep = [];
        foreach ($this->option('kecuali') as $range) {
            $parts = array_map('trim', explode(',', $range));
            if (count($parts) !== 2 || in_array('', $parts, true)) {
                throw new \InvalidArgumentException("--kecuali harus \"awal,akhir\", bukan \"{$range}\"");
            }
            $start = Carbon::parse($parts[0]);
            $end = $this->parseEnd($parts[1]);
            if ($end->lt($start)) {
                throw new \InvalidArgumentException("akhir --kecuali lebih awal dari awalnya: \"{$range}\"");
            }
            $keep[] = [$start, $end];
        }
        usort($keep, fn ($a, $b) => $a[0] <=> $b[0]);

        $segments = [];
        $cursor = $from;
        foreach ($keep as [$start, $end]) {
            if ($start->gt($cursor)) {
                $segments[] = [$cursor, $start->copy()->subSecond()->min($to)];
            }
            $cursor = $cursor->max($end->copy()->addSecond());
        }
        $segments[] = [$cursor, $to];

        return array_values(array_filter($segments, fn ($s) => $s[0]->lte($s[1])));
    }

    private function logs(Carbon $from, Carbon $to): Builder
    {
        return DB::table('sensor_logs')
            ->where('device_key', DeviceControl::DEVICE_KEY)
            ->whereBetween('recorded_at', [$from->format(self::DATE), $to->format(self::DATE)]);
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function temperatureGaps(array $segments): array
    {
        $gaps = [];
        foreach ($segments as [$from, $to]) {
            $start = $last = null;
            $flush = function () use (&$start, &$last, &$gaps) {
                if ($start !== null && strtotime($last) - strtotime($start) >= self::DHT_GAP) {
                    $gaps[] = [$start, $last];
                }
                $start = null;
            };
            foreach ($this->logs($from, $to)->orderBy('recorded_at')->select('recorded_at', 'temperature')->cursor() as $row) {
                if ($row->temperature !== null) {
                    $flush();
                    continue;
                }
                $start ??= $row->recorded_at;
                $last = $row->recorded_at;
            }
            $flush();
        }

        return $gaps;
    }

    private function loadMedians(array $segments): void
    {
        $values = [];
        foreach ($segments as [$from, $to]) {
            $rows = $this->logs($from, $to)
                ->join('zone_logs', 'zone_logs.sensor_log_id', '=', 'sensor_logs.id')
                ->whereIn('zone_id', $this->zones)->whereNotNull('soil_moisture')
                ->select('recorded_at', 'zone_id', 'soil_moisture')->cursor();
            foreach ($rows as $row) {
                $values[$row->zone_id][substr($row->recorded_at, 0, 10)][] = (float) $row->soil_moisture;
            }
        }

        $this->medians = [];
        foreach ($values as $zone => $days) {
            ksort($days);
            foreach ($days as $day => $soil) {
                $this->medians[$zone][strtotime("{$day} 12:00:00")] = (float) collect($soil)->median();
            }
        }
    }

    /** Kelembaban dasar: --dasar, atau median harian yang disambung garis lurus antar tengah hari */
    private function baseline(int $zone, int $time): float
    {
        if (isset($this->fixedBase[$zone])) {
            return $this->fixedBase[$zone];
        }

        $before = $after = null;
        foreach ($this->medians[$zone] as $at => $soil) {
            if ($at > $time) {
                $after = [$at, $soil];
                break;
            }
            $before = [$at, $soil];
        }
        if ($before === null || $after === null) {
            return ($before ?? $after)[1];
        }

        return $before[1] + ($after[1] - $before[1]) * ($time - $before[0]) / ($after[0] - $before[0]);
    }

    /** @return string[] hari dengan data cukup lengkap, sumber suhu & cahaya untuk hari kosong */
    private function donorDays(array $segments): array
    {
        $counts = [];
        foreach ($segments as [$from, $to]) {
            $rows = $this->logs($from, $to)->whereNotNull('temperature')->whereNotNull('light_level')
                ->select('recorded_at')->cursor();
            foreach ($rows as $row) {
                $day = substr($row->recorded_at, 0, 10);
                $counts[$day] = ($counts[$day] ?? 0) + 1;
            }
        }
        $enough = $counts ? max($counts) / 2 : 0;

        return array_keys(array_filter($counts, fn (int $count) => $count >= $enough));
    }

    private function processSegment(Carbon $from, Carbon $to, array $donors, bool $apply, int $seed, array &$report): void
    {
        $model = new SoilReconstruction(
            $this->zones,
            fn (int $zone, int $time) => $this->baseline($zone, $time),
            $this->pointsPerSecond,
            (int) round($this->dryHours[0] * 3600),
            (int) round($this->dryHours[1] * 3600),
            ZoneLog::maxValveGap(),
            seed: $seed,
        );
        $on = array_fill_keys($this->zones, false);

        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $rows = $this->logs($from->copy()->max($day), $to->copy()->min($day->copy()->endOfDay()))
                ->orderBy('recorded_at')->orderBy('id')->get(self::LOG_COLUMNS);
            $filledFrom = null;
            if ($rows->isEmpty() && $donors) {
                [$rows, $filledFrom] = $this->fillDay($day, $donors, $from, $to);
            }
            $zoneRows = $this->zoneRows($rows->pluck('id'));

            $updates = [];
            foreach ($rows as $row) {
                $recorded = $zoneRows->get($row->id, collect())->keyBy('zone_id');
                $values = $model->step(
                    strtotime($row->recorded_at),
                    $row->temperature === null ? null : (float) $row->temperature,
                    $row->light_level === null ? null : (float) $row->light_level,
                    $recorded->map(fn ($zone) => (bool) $zone->relay_status)->all(),
                );

                $newZones = [];
                foreach ($recorded->only($this->zones) as $zoneId => $zone) {
                    $value = $values[$zoneId];
                    if ($zone->soil_moisture === null) {
                        $value['soil_moisture'] = null;   // sensor tidak terpasang saat itu
                    }
                    $value['fuzzy_duration'] ??= $zone->fuzzy_duration;
                    $newZones[] = array_merge((array) $zone, $value);
                    $this->track($report, $row->recorded_at, $zone, $value, $on, $filledFrom);
                }

                if ($apply && $filledFrom) {
                    $this->insertRow($row, $newZones);
                } elseif ($apply) {
                    array_push($updates, ...$newZones);
                }
            }

            foreach (array_chunk($updates, self::CHUNK) as $chunk) {
                DB::table('zone_logs')->upsert($chunk, ['id'], ['soil_moisture', 'fuzzy_duration']);
            }
            if ($apply && !$filledFrom) {
                foreach ($rows->pluck('id')->chunk(self::CHUNK) as $ids) {
                    DB::table('sensor_logs')->whereIn('id', $ids->values())->update(['data_source' => SensorLog::SOURCE_RECONSTRUCTED]);
                }
            }
        }
    }

    /**
     * Baris untuk hari tanpa data: salinan hari terdekat (cuaca, mode, dan valve). Id tetap milik
     * baris sumber, supaya valve-nya ikut terbaca; insertRow() yang membuat baris baru.
     *
     * @return array{0: Collection, 1: string}
     */
    private function fillDay(Carbon $day, array $donors, Carbon $from, Carbon $to): array
    {
        $date = $day->toDateString();
        $donor = $this->nearestDay($date, $donors);

        $rows = $this->logs(Carbon::parse($donor), Carbon::parse($donor)->endOfDay())
            ->orderBy('recorded_at')->orderBy('id')->get(self::LOG_COLUMNS)
            ->each(function ($row) use ($date) {
                $row->recorded_at = $date . substr($row->recorded_at, 10);
            })
            ->filter(fn ($row) => $row->recorded_at >= $from->format(self::DATE) && $row->recorded_at <= $to->format(self::DATE))
            ->values();

        return [$rows, $donor];
    }

    /** Isi suhu & kelembaban udara yang kosong di luar periode rusak. Tanah dan valve tidak diubah. */
    private function copyClimate(Carbon $from, Carbon $to, array $segments, array $donors, bool $apply): int
    {
        $missing = $this->logs($from, $to)->whereNull('temperature')->where('data_source', SensorLog::SOURCE_DEVICE);
        foreach ($segments as [$start, $end]) {
            $missing->whereNotBetween('recorded_at', [$start->format(self::DATE), $end->format(self::DATE)]);
        }
        if ($apply) {
            $this->copyToArchive($missing);
        }

        $climate = [];   // hari sumber => [menit dalam hari => [suhu, kelembaban udara]]
        $count = 0;
        foreach ((clone $missing)->orderBy('id')->get(self::LOG_COLUMNS)->chunk(self::CHUNK) as $rows) {
            $updates = [];
            foreach ($rows as $row) {
                $day = substr($row->recorded_at, 0, 10);
                $donor = $this->nearestDay($day, array_diff($donors, [$day]));
                if ($donor === null) {
                    continue;
                }
                $climate[$donor] ??= $this->logs(Carbon::parse($donor), Carbon::parse($donor)->endOfDay())
                    ->whereNotNull('temperature')->whereNotNull('humidity')->orderBy('recorded_at')
                    ->get(['recorded_at', 'temperature', 'humidity'])
                    ->mapWithKeys(fn ($r) => [$this->minuteOfDay($r->recorded_at) => [$r->temperature, $r->humidity]])->all();

                $value = $this->closest($climate[$donor], $this->minuteOfDay($row->recorded_at));
                if ($value === null) {
                    continue;
                }
                $updates[] = array_merge((array) $row, [
                    'temperature' => $value[0],
                    'humidity' => $row->humidity ?? $value[1],
                    'data_source' => SensorLog::SOURCE_CLIMATE_COPIED,
                ]);
            }
            $count += count($updates);
            if ($apply && $updates) {
                DB::table('sensor_logs')->upsert($updates, ['id'], ['temperature', 'humidity', 'data_source']);
            }
        }

        return $count;
    }

    private function minuteOfDay(string $recordedAt): int
    {
        return (int) substr($recordedAt, 11, 2) * 60 + (int) substr($recordedAt, 14, 2);
    }

    /** Nilai pada menit terdekat */
    private function closest(array $byMinute, int $minute): ?array
    {
        for ($offset = 0; $offset < 1440; $offset++) {
            $value = $byMinute[$minute - $offset] ?? $byMinute[$minute + $offset] ?? null;
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function nearestDay(string $day, array $donors): ?string
    {
        $distance = fn (string $donor) => abs(strtotime($donor) - strtotime($day));
        usort($donors, fn ($a, $b) => $distance($a) <=> $distance($b));

        return $donors[0] ?? null;
    }

    /** @return Collection sensor_log_id => baris zone_logs */
    private function zoneRows(Collection $logIds): Collection
    {
        return $logIds->chunk(self::CHUNK)
            ->flatMap(fn (Collection $ids) => DB::table('zone_logs')->whereIn('sensor_log_id', $ids->values())->get(self::ZONE_COLUMNS))
            ->groupBy('sensor_log_id');
    }

    /** Baris baru untuk hari kosong */
    private function insertRow(object $source, array $zones): void
    {
        $stamps = ['created_at' => $source->recorded_at, 'updated_at' => $source->recorded_at];
        $row = array_merge((array) $source, ['data_source' => SensorLog::SOURCE_DAY_COPIED], $stamps);
        unset($row['id']);
        $id = DB::table('sensor_logs')->insertGetId($row);

        DB::table('zone_logs')->insert(array_map(function (array $zone) use ($id, $stamps) {
            unset($zone['id']);

            return array_merge($zone, ['sensor_log_id' => $id], $stamps);
        }, $zones));
    }

    private function track(array &$report, string $recordedAt, object $old, array $new, array &$on, ?string $filledFrom): void
    {
        $day = substr($recordedAt, 0, 10);
        $report[$day] ??= ['oldSum' => 0, 'oldCount' => 0, 'sum' => 0, 'count' => 0, 'max' => 0, 'starts' => 0, 'filledFrom' => $filledFrom];

        if ($new['soil_moisture'] !== null) {
            if (!$filledFrom) {
                $report[$day]['oldSum'] += $old->soil_moisture;
                $report[$day]['oldCount']++;
            }
            $report[$day]['sum'] += $new['soil_moisture'];
            $report[$day]['count']++;
            $report[$day]['max'] = max($report[$day]['max'], $new['soil_moisture']);
        }
        $report[$day]['starts'] += $old->relay_status && !$on[$old->zone_id] ? 1 : 0;
        $on[$old->zone_id] = (bool) $old->relay_status;
    }

    private function copyToArchive(Builder $logs): void
    {
        DB::table('zone_logs_asli')->insertUsing(self::ZONE_COLUMNS, DB::table('zone_logs')
            ->whereIn('sensor_log_id', (clone $logs)->select('id'))->select(self::ZONE_COLUMNS));
        DB::table('sensor_logs_asli')->insertUsing(self::LOG_COLUMNS, (clone $logs)->select(self::LOG_COLUMNS));
    }

    private function restore(): int
    {
        if (!DB::table('sensor_logs_asli')->exists()) {
            $this->error('Arsip data asli kosong, tidak ada yang dipulihkan.');
            return self::FAILURE;
        }

        $count = DB::transaction(function (): int {
            // zone_logs ikut terhapus lewat cascade
            DB::table('sensor_logs')->where('data_source', '!=', SensorLog::SOURCE_DEVICE)->delete();

            foreach (['sensor_logs' => self::LOG_COLUMNS, 'zone_logs' => self::ZONE_COLUMNS] as $table => $columns) {
                DB::table($table)->insertUsing($columns, DB::table("{$table}_asli")->select($columns));
            }
            DB::table('zone_logs_asli')->delete();

            return DB::table('sensor_logs_asli')->delete();
        });
        $this->info("{$count} baris riwayat asli dipulihkan.");

        return self::SUCCESS;
    }
}

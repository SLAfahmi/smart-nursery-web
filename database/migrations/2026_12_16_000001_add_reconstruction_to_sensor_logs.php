<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat periode sensor tanah rusak (DHT22 di 5V) diganti lewat `nursery:rekonstruksi-riwayat`.
 * - sensor_logs.data_source: 'alat' = dikirim ESP32, 'rekonstruksi' = tanah hasil hitungan,
 *   'salin-hari' = hari tanpa data, disalin dari hari lain (termasuk valve), tanah hasil hitungan,
 *   'salin-suhu' = suhu & kelembaban udara disalin dari hari lain.
 * - *_asli: salinan baris asli sebelum diganti. Tanpa foreign key, supaya tidak ikut
 *   terhapus oleh model:prune atau tombol Hapus Log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sensor_logs', function (Blueprint $table) {
            $table->string('data_source', 16)->default('alat')->after('is_offline_data')->comment('alat, rekonstruksi, salin-hari, salin-suhu');
        });

        Schema::create('sensor_logs_asli', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->string('device_key');
            $table->float('temperature')->nullable();
            $table->float('humidity')->nullable();
            $table->float('light_level')->nullable();
            $table->tinyInteger('system_mode')->default(0);
            $table->boolean('relay_main')->default(false);
            $table->boolean('is_offline_data')->default(false);
            $table->string('data_source', 16)->default('alat');
            $table->timestamp('recorded_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('zone_logs_asli', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->unsignedBigInteger('sensor_log_id')->index();
            $table->tinyInteger('zone_id');
            $table->float('soil_moisture')->nullable();
            $table->boolean('relay_status')->default(false);
            $table->string('state', 16)->default('idle');
            $table->float('fuzzy_duration')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Arsip adalah satu-satunya salinan data asli di database
        if (DB::table('sensor_logs_asli')->exists()) {
            throw new RuntimeException('Arsip data asli masih berisi. Jalankan dulu: php artisan nursery:rekonstruksi-riwayat --batalkan');
        }

        Schema::dropIfExists('zone_logs_asli');
        Schema::dropIfExists('sensor_logs_asli');
        Schema::table('sensor_logs', function (Blueprint $table) {
            $table->dropColumn('data_source');
        });
    }
};

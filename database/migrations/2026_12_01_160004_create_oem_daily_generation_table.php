<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Day-wise kWh rollup served by API 3 (generation/daily).
     * Filled nightly by `php artisan pmsgmby:sync` from
     * telemetry_daily_tkwh (server_flag=1) and solar_power_logs (server_flag=0).
     */
    public function up(): void
    {
        Schema::create('oem_daily_generation', function (Blueprint $table) {
            $table->id();
            $table->string('normalized_serial', 50);
            $table->date('date');
            $table->decimal('energy_kwh', 12, 3)->nullable();    // null = no data received
            $table->string('data_status', 10)->nullable();       // ACTUAL | PARTIAL | NO_DATA
            $table->decimal('lifetime_kwh', 14, 3)->nullable();  // cumulative counter at end of day
            $table->timestamps();

            $table->unique(['normalized_serial', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oem_daily_generation');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * OEM device registry served by API 2 (devices/verify) and joined by API 3.
     * Populated by `php artisan pmsgmby:sync` from clients/dongles/plant_infos —
     * existing tables are only READ, never altered.
     */
    public function up(): void
    {
        Schema::create('oem_devices', function (Blueprint $table) {
            $table->id();
            $table->string('serial', 50);                      // inverter serial as registered
            $table->string('normalized_serial', 50)->unique(); // Section 6.2 normalisation
            $table->unsignedBigInteger('client_id')->nullable()->index();
            $table->string('gateway_serial', 50)->nullable();
            $table->string('normalized_gateway_serial', 50)->nullable()->index();
            $table->string('imei', 15)->nullable();
            $table->string('connectivity_type', 10)->default('OTHER'); // WIFI | M2M_SIM | OTHER
            $table->string('model', 50)->nullable();
            $table->string('firmware_version', 20)->nullable();
            $table->decimal('rated_capacity_kw', 10, 3)->nullable();
            $table->string('plant_name', 100)->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('latitude', 10, 6)->nullable();
            $table->decimal('longitude', 10, 6)->nullable();
            $table->timestamp('first_communication_at')->nullable();
            $table->timestamp('last_communication_at')->nullable();
            $table->tinyInteger('server_flag')->default(0);    // 0 Aotai, 1 adralabs, 2 TP-Link
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oem_devices');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('oem_daily_generation', function (Blueprint $table) {
            $table->decimal('energy_kwh', 16, 3)->nullable()->change();
            $table->decimal('lifetime_kwh', 20, 3)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('oem_daily_generation', function (Blueprint $table) {
            $table->decimal('energy_kwh', 12, 3)->nullable()->change();
            $table->decimal('lifetime_kwh', 14, 3)->nullable()->change();
        });
    }
};

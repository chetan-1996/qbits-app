<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('plant_infos', function (Blueprint $table) {
            $table->index(['atun', 'server_flag'], 'plant_infos_atun_server_flag');
        });

        Schema::table('inverters', function (Blueprint $table) {
            $table->index(['plant_id', 'atun'], 'inverters_plant_atun');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inverters', function (Blueprint $table) {
            $table->dropIndex('inverters_plant_atun');
        });

        Schema::table('plant_infos', function (Blueprint $table) {
            $table->dropIndex('plant_infos_atun_server_flag');
        });
    }
};

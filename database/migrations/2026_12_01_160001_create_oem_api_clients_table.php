<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oem_api_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->nullable();          // e.g. "National Portal — UAT"
            $table->string('client_id', 64)->unique();        // issued to National Portal
            $table->string('secret_hash', 255);               // current active clientSecret (hashed)
            $table->string('secret_hash_previous', 255)->nullable(); // overlap during rotation
            $table->timestamp('rotation_ends_at')->nullable(); // old secret valid until
            $table->string('environment', 20)->default('production'); // uat | production
            $table->string('status', 20)->default('active');  // active | disabled
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oem_api_clients');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oem_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('jti', 64)->unique();              // JWT ID claim
            $table->foreignId('oem_api_client_id')->constrained()->cascadeOnDelete();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at')->index();
            $table->boolean('revoked')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oem_api_tokens');
    }
};

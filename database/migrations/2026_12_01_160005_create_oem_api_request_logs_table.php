<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Traceability log — Spec Section 9.4: X-Request-ID, timestamp, endpoint,
     * HTTP status and code for every call, retained at least 90 days.
     * Never stores request bodies (no credentials/tokens in logs — Section 3.4).
     */
    public function up(): void
    {
        Schema::create('oem_api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 36)->index();
            $table->string('ip', 45);
            $table->string('method', 10);
            $table->string('endpoint', 100)->index();
            $table->unsignedSmallInteger('http_status');
            $table->string('code', 9)->index();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oem_api_request_logs');
    }
};

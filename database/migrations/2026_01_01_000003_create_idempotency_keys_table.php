<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();

            // Scoped per-user, per-route so two different users (or two
            // different endpoints) can safely reuse the same key value.
            $table->string('key');
            $table->foreignId('user_id')->constrained();
            $table->string('route');

            // Hash of the request body. If a client reuses the same key
            // with a DIFFERENT payload we treat it as a client bug and
            // reject with 422, instead of silently returning a mismatched
            // cached response.
            $table->string('request_hash');

            $table->unsignedSmallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();

            // 'processing' lets us detect two truly-simultaneous requests
            // with the same key (see IdempotencyService).
            $table->string('state')->default('processing'); // processing | completed

            $table->timestamps();

            $table->unique(['user_id', 'route', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};

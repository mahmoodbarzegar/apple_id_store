<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('total_cents');

            // pending_payment -> paid -> delivering -> delivered
            //                                      \-> failed
            //                 -> cancelled / refunded
            $table->string('status')->default('pending_payment');

            $table->unsignedTinyInteger('delivery_attempts')->default(0);
            $table->text('delivery_error')->nullable();
            $table->string('delivered_payload')->nullable(); // e.g. the delivered Apple ID/credentials reference

            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('refunded_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};

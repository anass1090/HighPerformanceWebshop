<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->integer('price_cents');
            $table->integer('initial_stock');
            $table->integer('stock'); // Signed integer so V1 naive overselling visibly goes negative!
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('guest_email');
            $table->string('card_fingerprint');
            $table->string('idempotency_key')->nullable();
            $table->string('status')->default('paid'); // paid | failed
            $table->string('payment_ref')->nullable();
            $table->integer('amount_cents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
        Schema::dropIfExists('products');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Version 2: an order is saved as "pending" before the payment and only becomes "paid" after it, and the stock can
 * never go below 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Orders from version 1 were only saved after a successful payment, so they're all paid.
            $table->string('status')->default('paid')->index();
            // A pending order has no payment yet.
            $table->string('payment_ref')->nullable()->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status')->default('pending')->change();
        });

        // Version 1 load tests left the stock below 0. It's test data, so set it to 0 to be able to add the check.
        DB::statement('UPDATE products SET stock = 0 WHERE stock < 0');

        // Safety net: if any code ever tries to take the stock below 0, the database refuses the change.
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_stock_not_negative CHECK (stock >= 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_stock_not_negative');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};

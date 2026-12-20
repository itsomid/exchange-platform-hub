<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coins such as BABYDOGE cost less than 0.00000001 USDT, so 8 decimals stored their price as 0.
 * An OTC order is settled with otc_orders.price, so it needs the same precision as the market price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exchange_prices', function (Blueprint $table) {
            $table->decimal('price', 30, 18)->default(0)->change();
            $table->decimal('open_price', 30, 18)->default(0)->change();
        });
        Schema::table('otc_orders', function (Blueprint $table) {
            $table->decimal('price', 30, 18)->change();
        });
        // The migration that first added coin_price is not in the repo, so a new database does not have it.
        $exists = Schema::hasColumn('transactions', 'coin_price');
        Schema::table('transactions', function (Blueprint $table) use ($exists) {
            $column = $table->decimal('coin_price', 30, 18)->nullable();
            $exists ? $column->change() : $column->after('balance');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_prices', function (Blueprint $table) {
            $table->decimal('price', 18, 8)->default(0)->change();
            $table->decimal('open_price', 18, 8)->default(0)->change();
        });
        Schema::table('otc_orders', function (Blueprint $table) {
            $table->decimal('price', 18, 8)->change();
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('coin_price', 20, 8)->nullable()->change();
        });
    }
};

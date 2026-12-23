<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_currency_cancellations', function (Blueprint $table) {
            // true: tiers at a loss refund principal − loss. false (how every earlier
            // run settled): the exchange absorbs the loss and refunds the full principal.
            $table->boolean('deduct_loss')->default(false)->after('pay_profit');
        });
    }

    public function down(): void
    {
        Schema::table('bot_currency_cancellations', function (Blueprint $table) {
            $table->dropColumn('deduct_loss');
        });
    }
};

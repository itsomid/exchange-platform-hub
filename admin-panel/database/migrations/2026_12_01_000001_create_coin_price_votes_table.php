<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coin_price_votes', function (Blueprint $table) {
            $table->id();
            $table->string('symbol', 20);
            $table->string('direction', 8);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('voter_token')->nullable();
            $table->timestamps();

            $table->unique(['symbol', 'user_id']);
            $table->unique(['symbol', 'voter_token']);
            $table->index('symbol');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coin_price_votes');
    }
};

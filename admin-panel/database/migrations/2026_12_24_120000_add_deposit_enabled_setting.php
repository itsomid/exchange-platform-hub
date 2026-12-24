<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->where('key', 'deposit_enabled')->exists()) {
            return;
        }

        DB::table('settings')->insert([
            'key' => 'deposit_enabled',
            'name' => 'وضعیت فعال‌سازی واریز',
            'value' => '0',
            'type' => 'boolean',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'deposit_enabled')->delete();
    }
};

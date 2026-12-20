<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        DB::table('permissions')
            ->where('name', 'site-menu')
            ->where('guard_name', 'admin')
            ->update([
                'persian_name' => 'مدیریت منوی لندینگ',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        DB::table('permissions')
            ->where('name', 'site-menu')
            ->where('guard_name', 'admin')
            ->update([
                'persian_name' => 'مدیریت منوی سایت',
                'updated_at' => now(),
            ]);
    }
};

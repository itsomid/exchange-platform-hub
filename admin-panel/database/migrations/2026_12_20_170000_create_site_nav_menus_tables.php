<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_nav_menus', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('title', 80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('site_nav_menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_nav_menu_id')->constrained('site_nav_menus')->cascadeOnDelete();
            $table->string('title', 80);
            $table->string('description', 160)->nullable();
            $table->string('url', 500);
            $table->string('icon', 40);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('open_in_new_tab')->default(true);
            $table->timestamps();

            $table->index(['site_nav_menu_id', 'sort_order']);
        });

        $this->ensurePermission();
        $this->seedEducationMenu();
    }

    public function down(): void
    {
        Schema::dropIfExists('site_nav_menu_items');
        Schema::dropIfExists('site_nav_menus');

        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('name', 'site-menu')
            ->where('guard_name', 'admin')
            ->value('id');

        if (! $permissionId) {
            return;
        }

        if (Schema::hasTable('role_has_permissions')) {
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
        }

        DB::table('permissions')->where('id', $permissionId)->delete();
    }

    private function ensurePermission(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('name', 'site-menu')
            ->where('guard_name', 'admin')
            ->value('id');

        if (! $permissionId) {
            $permissionId = DB::table('permissions')->insertGetId([
                'name' => 'site-menu',
                'persian_name' => 'مدیریت منوی لندینگ',
                'guard_name' => 'admin',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasTable('roles') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $roleIds = DB::table('roles')
            ->whereIn('name', ['admin', 'super_admin'])
            ->where('guard_name', 'admin')
            ->pluck('id');

        foreach ($roleIds as $roleId) {
            $exists = DB::table('role_has_permissions')
                ->where('permission_id', $permissionId)
                ->where('role_id', $roleId)
                ->exists();

            if (! $exists) {
                DB::table('role_has_permissions')->insert([
                    'permission_id' => $permissionId,
                    'role_id' => $roleId,
                ]);
            }
        }
    }

    private function seedEducationMenu(): void
    {
        if (DB::table('site_nav_menus')->where('key', 'education')->exists()) {
            return;
        }

        $now = now();
        $menuId = DB::table('site_nav_menus')->insertGetId([
            'key' => 'education',
            'title' => 'آموزش',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $items = [
            ['آموزش بلاکچین و فناوری‌ها', 'ساختار شبکه، قرارداد هوشمند و وب ۳', 'https://bitexroom.com/cat/crypto-learning/blockchain-and-technology-guide', 'edu-chain'],
            ['آموزش کیف پول و امنیت', 'نگهداری امن کلید و عبارت بازیابی', 'https://bitexroom.com/cat/crypto-learning/wallets-and-crypto-security-guide', 'edu-shield'],
            ['آموزش بیت کوین', 'از مفاهیم پایه تا خرید و فروش', 'https://bitexroom.com/cat/crypto-learning/bitcoin-guides', 'edu-bitcoin'],
            ['آموزش آلت‌کوین‌ها', 'شناخت پروژه‌ها و سنجش ریسک', 'https://bitexroom.com/cat/crypto-learning/altcoin-guides', 'edu-coins'],
            ['آموزش تحلیل بازار', 'تحلیل تکنیکال و فاندامنتال', 'https://bitexroom.com/cat/crypto-learning/market-analysis-guides', 'edu-chart'],
            ['آموزش سرمایه‌گذاری', 'ساخت سبد و مدیریت سرمایه', 'https://bitexroom.com/cat/crypto-learning/invest-in-crypto-guide', 'edu-earn'],
            ['آموزش کسب درآمد', 'روش‌ها، مزیت‌ها و ریسک هر مدل', 'https://bitexroom.com/cat/crypto-learning/guide-to-earning-crypto', 'edu-trade'],
            ['آموزش ابزارها', 'نمودار، داده آنچین و ماشین‌حساب', 'https://bitexroom.com/cat/crypto-learning/crypto-tools', 'edu-tools'],
        ];

        foreach ($items as $index => [$title, $description, $url, $icon]) {
            DB::table('site_nav_menu_items')->insert([
                'site_nav_menu_id' => $menuId,
                'title' => $title,
                'description' => $description,
                'url' => $url,
                'icon' => $icon,
                'sort_order' => $index + 1,
                'is_active' => true,
                'open_in_new_tab' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};

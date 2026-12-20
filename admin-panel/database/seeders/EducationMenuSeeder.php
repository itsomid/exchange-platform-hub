<?php

namespace Database\Seeders;

use App\Models\SiteNavMenu;
use App\Services\Site\EducationMenuCache;
use Illuminate\Database\Seeder;

class EducationMenuSeeder extends Seeder
{
    public function run(): void
    {
        $menu = SiteNavMenu::query()->firstOrCreate(
            ['key' => SiteNavMenu::EDUCATION_KEY],
            [
                'title' => 'آموزش',
                'is_active' => true,
            ],
        );

        if ($menu->items()->exists()) {
            EducationMenuCache::rebuild();

            return;
        }

        foreach ($this->items() as $index => $item) {
            $menu->items()->create([
                ...$item,
                'sort_order' => $index + 1,
                'is_active' => true,
                'open_in_new_tab' => true,
            ]);
        }

        EducationMenuCache::rebuild();
    }

    /**
     * @return list<array{title: string, description: string, url: string, icon: string}>
     */
    private function items(): array
    {
        return [
            [
                'title' => 'آموزش بلاکچین و فناوری‌ها',
                'description' => 'ساختار شبکه، قرارداد هوشمند و وب ۳',
                'url' => 'https://bitexroom.com/cat/crypto-learning/blockchain-and-technology-guide',
                'icon' => 'edu-chain',
            ],
            [
                'title' => 'آموزش کیف پول و امنیت',
                'description' => 'نگهداری امن کلید و عبارت بازیابی',
                'url' => 'https://bitexroom.com/cat/crypto-learning/wallets-and-crypto-security-guide',
                'icon' => 'edu-shield',
            ],
            [
                'title' => 'آموزش بیت کوین',
                'description' => 'از مفاهیم پایه تا خرید و فروش',
                'url' => 'https://bitexroom.com/cat/crypto-learning/bitcoin-guides',
                'icon' => 'edu-bitcoin',
            ],
            [
                'title' => 'آموزش آلت‌کوین‌ها',
                'description' => 'شناخت پروژه‌ها و سنجش ریسک',
                'url' => 'https://bitexroom.com/cat/crypto-learning/altcoin-guides',
                'icon' => 'edu-coins',
            ],
            [
                'title' => 'آموزش تحلیل بازار',
                'description' => 'تحلیل تکنیکال و فاندامنتال',
                'url' => 'https://bitexroom.com/cat/crypto-learning/market-analysis-guides',
                'icon' => 'edu-chart',
            ],
            [
                'title' => 'آموزش سرمایه‌گذاری',
                'description' => 'ساخت سبد و مدیریت سرمایه',
                'url' => 'https://bitexroom.com/cat/crypto-learning/invest-in-crypto-guide',
                'icon' => 'edu-earn',
            ],
            [
                'title' => 'آموزش کسب درآمد',
                'description' => 'روش‌ها، مزیت‌ها و ریسک هر مدل',
                'url' => 'https://bitexroom.com/cat/crypto-learning/guide-to-earning-crypto',
                'icon' => 'edu-trade',
            ],
            [
                'title' => 'آموزش ابزارها',
                'description' => 'نمودار، داده آنچین و ماشین‌حساب',
                'url' => 'https://bitexroom.com/cat/crypto-learning/crypto-tools',
                'icon' => 'edu-tools',
            ],
        ];
    }
}

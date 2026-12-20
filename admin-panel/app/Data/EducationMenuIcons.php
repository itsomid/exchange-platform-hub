<?php

namespace App\Data;

class EducationMenuIcons
{
    /**
     * @return list<array{key: string, label: string, group: string, svg: string}>
     */
    public static function all(): array
    {
        return [
            ['key' => 'edu-book', 'label' => 'کتاب راهنما', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M5 5.5A2.5 2.5 0 0 1 7.5 3H19v15.5H7.5A2.5 2.5 0 0 0 5 21V5.5Z"/><path d="M5 18.5A2.5 2.5 0 0 1 7.5 16H19"/><path d="M12 8.2c0-1 .8-1.7 1.8-1.7s1.7.7 1.7 1.6c0 1.4-1.7 1.5-1.7 2.8"/><path d="M13.8 13.2h.01"/>')],
            ['key' => 'edu-cap', 'label' => 'کلاه فارغ‌التحصیلی', 'group' => 'bitpin', 'svg' => self::wrap('<path d="m3 10 9-4.5L21 10l-9 4.5L3 10Z"/><path d="M7 12.2v4.1c0 1.2 2.2 2.2 5 2.2s5-1 5-2.2v-4.1"/><path d="M21 10v5"/>')],
            ['key' => 'edu-news', 'label' => 'اخبار', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M6 5.5h9.5A2.5 2.5 0 0 1 18 8v11H7.5A2.5 2.5 0 0 1 5 16.5V8A2.5 2.5 0 0 1 7.5 5.5"/><path d="M8.5 9.5h6"/><path d="M8.5 13h6"/><path d="M8.5 16.5H12"/><path d="M18 9h1.5A1.5 1.5 0 0 1 21 10.5V17a2 2 0 0 1-2 2h-1"/>')],
            ['key' => 'edu-chart', 'label' => 'تحلیل بازار', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M4 19h16"/><path d="M7 16v-4"/><path d="M12 16V8"/><path d="M17 16v-7"/><path d="m6 10 4-3 3 2 5-5"/>')],
            ['key' => 'edu-trade', 'label' => 'خرید و فروش', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M7 7h11"/><path d="m15 4 3 3-3 3"/><path d="M17 17H6"/><path d="m9 14-3 3 3 3"/>')],
            ['key' => 'edu-shield', 'label' => 'امنیت', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M12 3.5 5.5 6v5.2c0 4 2.7 6.8 6.5 8.3 3.8-1.5 6.5-4.3 6.5-8.3V6L12 3.5Z"/><path d="m9.2 12 1.9 1.9 3.8-3.8"/>')],
            ['key' => 'edu-help', 'label' => 'راهنما', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M5 12a7 7 0 0 1 14 0"/><path d="M5 12v3.5A1.5 1.5 0 0 0 6.5 17H8v-5H6.5A1.5 1.5 0 0 0 5 13.5V12Z"/><path d="M19 12v1.5A1.5 1.5 0 0 1 17.5 15H16v-5h1.5A1.5 1.5 0 0 1 19 11.5V12Z"/><path d="M16 17.5c0 1.4-1.6 2.5-4 2.5"/>')],
            ['key' => 'edu-fee', 'label' => 'کارمزد', 'group' => 'bitpin', 'svg' => self::wrap('<path d="M5 8h6"/><path d="M15 8h4"/><path d="M5 16h4"/><path d="M13 16h6"/><circle cx="13" cy="8" r="2"/><circle cx="11" cy="16" r="2"/>')],
            ['key' => 'edu-bitcoin', 'label' => 'بیت‌کوین', 'group' => 'default', 'svg' => self::wrap('<circle cx="12" cy="12" r="8.5"/><path d="M10 8.5h3.2a1.8 1.8 0 0 1 0 3.6H10V8.5Z"/><path d="M10 12.1h3.6a1.9 1.9 0 0 1 0 3.8H10v-3.8Z"/><path d="M11.2 7v1.5"/><path d="M13.4 7v1.5"/><path d="M11.2 15.9V17.5"/><path d="M13.4 15.9V17.5"/>')],
            ['key' => 'edu-chain', 'label' => 'بلاکچین', 'group' => 'default', 'svg' => self::wrap('<rect x="3.5" y="4" width="7" height="7" rx="1.4"/><rect x="13.5" y="4" width="7" height="7" rx="1.4"/><rect x="8.5" y="13" width="7" height="7" rx="1.4"/><path d="M10.5 7.5h3"/><path d="M12 11v2"/>')],
            ['key' => 'edu-wallet', 'label' => 'کیف پول', 'group' => 'default', 'svg' => self::wrap('<path d="M4.5 8.5A2.5 2.5 0 0 1 7 6h10.5A2.5 2.5 0 0 1 20 8.5v9A2.5 2.5 0 0 1 17.5 20H7A2.5 2.5 0 0 1 4.5 17.5v-9Z"/><path d="M4.5 10.5H20"/><circle cx="16" cy="14.5" r="1"/>')],
            ['key' => 'edu-tools', 'label' => 'ابزارها', 'group' => 'default', 'svg' => self::wrap('<path d="M14.5 6.5a3.5 3.5 0 0 0-4.7 4.4L4.5 16.2 7.8 19.5l5.3-5.3a3.5 3.5 0 0 0 4.4-4.7L15.2 11.8 12.2 8.8l2.3-2.3Z"/>')],
            ['key' => 'edu-coins', 'label' => 'آلت‌کوین', 'group' => 'default', 'svg' => self::wrap('<ellipse cx="12" cy="7" rx="6.5" ry="2.5"/><path d="M5.5 7v4c0 1.4 2.9 2.5 6.5 2.5s6.5-1.1 6.5-2.5V7"/><path d="M5.5 11v4c0 1.4 2.9 2.5 6.5 2.5s6.5-1.1 6.5-2.5v-4"/>')],
            ['key' => 'edu-earn', 'label' => 'سرمایه‌گذاری', 'group' => 'default', 'svg' => self::wrap('<path d="M4 16.5 9 11l3.5 3.5L20 7"/><path d="M14.5 7H20v5.5"/>')],
            ['key' => 'edu-lock', 'label' => 'قفل امنیتی', 'group' => 'default', 'svg' => self::wrap('<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8.5a4 4 0 0 1 8 0V11"/><path d="M12 14.5v2"/>')],
            ['key' => 'edu-rocket', 'label' => 'شروع مسیر', 'group' => 'default', 'svg' => self::wrap('<path d="M12 3.5c3.2 2.2 5 5.6 5 9.2 0 1.4-.3 2.6-.8 3.7L12 20.5l-4.2-4.1A8.4 8.4 0 0 1 7 12.7c0-3.6 1.8-7 5-9.2Z"/><circle cx="12" cy="11" r="1.6"/><path d="M8.2 16.8 6 20"/><path d="M15.8 16.8 18 20"/>')],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_column(self::all(), 'key');
    }

    public static function svg(string $key): string
    {
        foreach (self::all() as $icon) {
            if ($icon['key'] === $key) {
                return $icon['svg'];
            }
        }

        return self::all()[0]['svg'];
    }

    public static function groupLabel(string $group): string
    {
        return $group === 'bitpin' ? 'آیکون‌های منوی آموزش بیت‌پین' : 'آیکون‌های پیش‌فرض';
    }

    private static function wrap(string $inner): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$inner.'</svg>';
    }
}

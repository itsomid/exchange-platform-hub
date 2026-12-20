<?php

namespace App\Services\Site;

use App\Models\SiteNavMenu;
use Illuminate\Support\Facades\Cache;

class EducationMenuCache
{
    public const KEY = 'site:education-menu:v1';

    public static function get(): array
    {
        $cached = self::store()->get(self::KEY);

        if (is_array($cached)) {
            return $cached;
        }

        return self::rebuild();
    }

    public static function rebuild(): array
    {
        $payload = self::build();

        self::store()->forget(self::KEY);
        self::store()->forever(self::KEY, $payload);

        return $payload;
    }

    public static function build(): array
    {
        $menu = SiteNavMenu::query()
            ->where('key', SiteNavMenu::EDUCATION_KEY)
            ->where('is_active', true)
            ->first();

        if (! $menu) {
            return [
                'key' => SiteNavMenu::EDUCATION_KEY,
                'title' => null,
                'items' => [],
            ];
        }

        $items = $menu->items()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn ($item) => [
                'id' => $item->id,
                'title' => $item->title,
                'description' => $item->description,
                'url' => $item->url,
                'icon' => $item->icon,
                'open_in_new_tab' => (bool) $item->open_in_new_tab,
            ])
            ->values()
            ->all();

        return [
            'key' => $menu->key,
            'title' => $menu->title,
            'items' => $items,
        ];
    }

    private static function store()
    {
        return Cache::store('shared');
    }
}

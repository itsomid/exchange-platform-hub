<?php

namespace App\Models;

use App\Services\Site\EducationMenuCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteNavMenuItem extends Model
{
    protected $fillable = [
        'site_nav_menu_id',
        'title',
        'description',
        'url',
        'icon',
        'sort_order',
        'is_active',
        'open_in_new_tab',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'open_in_new_tab' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function menu(): BelongsTo
    {
        return $this->belongsTo(SiteNavMenu::class, 'site_nav_menu_id');
    }

    protected static function booted(): void
    {
        static::saved(fn () => EducationMenuCache::rebuild());
        static::deleted(fn () => EducationMenuCache::rebuild());
    }
}

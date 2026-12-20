<?php

namespace App\Models;

use App\Services\Site\EducationMenuCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiteNavMenu extends Model
{
    public const EDUCATION_KEY = 'education';

    protected $fillable = [
        'key',
        'title',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SiteNavMenuItem::class)->orderBy('sort_order');
    }

    public static function education(): self
    {
        return static::query()->firstOrCreate(
            ['key' => self::EDUCATION_KEY],
            [
                'title' => 'آموزش',
                'is_active' => true,
            ],
        );
    }

    protected static function booted(): void
    {
        static::saved(fn () => EducationMenuCache::rebuild());
        static::deleted(fn () => EducationMenuCache::rebuild());
    }
}

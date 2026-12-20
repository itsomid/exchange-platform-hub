<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Price columns keep 18 decimals. Reading one gives the usual 8, and more only when the price has them.
 */
class Price implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::trim((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }

    public static function trim(string $price): string
    {
        if (stripos($price, 'e') !== false) {
            $price = number_format((float) $price, 18, '.', '');
        }
        [$integer, $decimals] = explode('.', $price) + [1 => ''];

        return $integer . '.' . str_pad(rtrim($decimals, '0'), 8, '0');
    }
}

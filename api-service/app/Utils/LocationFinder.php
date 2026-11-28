<?php

namespace App\Utils;

class LocationFinder
{
    public static function getCountryAndCity(string $ip)
    {
        if ($ip === '127.0.0.1' || $ip === '::1' || self::isPrivateIp($ip)) {
            return 'شبکه محلی';
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "http://ip-api.com/json/{$ip}?fields=country,city");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $response = curl_exec($ch);
        curl_close($ch);

        $data = json_decode($response, true);

        if (! is_array($data) || empty($data['country'])) {
            return '';
        }

        return trim($data['country'].' '.($data['city'] ?? ''));
    }

    private static function isPrivateIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}

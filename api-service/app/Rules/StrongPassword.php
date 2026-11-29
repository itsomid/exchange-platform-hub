<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Password policy for exchange users. The same checks are mirrored in
 * bitex-frontend-app src/composable/usePasswordPolicy.js.
 */
class StrongPassword implements ValidationRule
{
    public const MIN_LENGTH = 8;

    /**
     * @param  array<int, string>  $forbiddenTokens
     */
    public function __construct(private readonly array $forbiddenTokens = []) {}

    /**
     * Patterns are valid in both PHP (PCRE) and JavaScript.
     *
     * @return array<int, array{key: string, pattern: string, flags: string, must_match: bool}>
     */
    public static function checks(): array
    {
        return [
            ['key' => 'length', 'pattern' => '^[\s\S]{'.self::MIN_LENGTH.',}$', 'flags' => '', 'must_match' => true],
            ['key' => 'lower', 'pattern' => '[a-z]', 'flags' => '', 'must_match' => true],
            ['key' => 'upper', 'pattern' => '[A-Z]', 'flags' => '', 'must_match' => true],
            ['key' => 'digit', 'pattern' => '[0-9]', 'flags' => '', 'must_match' => true],
            ['key' => 'special', 'pattern' => '[^A-Za-z0-9\s]', 'flags' => '', 'must_match' => true],
            ['key' => 'weak', 'pattern' => 'password|passwd|qwerty|admin|letmein|welcome|bitex|(\d)\1{3,}|0123|1234|2345|3456|4567|5678|6789|abcd', 'flags' => 'i', 'must_match' => false],
        ];
    }

    /**
     * Lower-cased personal values (email name, mobile) the password must not contain.
     *
     * @return array<int, string>
     */
    public static function forbiddenTokens(?string $email, ?string $mobile = null): array
    {
        $local = strstr((string) $email, '@', true) ?: '';

        return array_values(array_unique(array_filter(
            array_map(
                static fn ($token) => mb_strtolower(trim((string) $token)),
                [$local, $mobile]
            ),
            static fn (string $token) => mb_strlen($token) >= 4
        )));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = (string) $value;

        foreach (self::checks() as $check) {
            $matched = preg_match('~'.$check['pattern'].'~'.$check['flags'], $value) === 1;

            if ($matched !== $check['must_match']) {
                $fail(__('validation.password_requirements.'.$check['key']));
            }
        }

        $lower = mb_strtolower($value);

        foreach ($this->normalizedTokens() as $token) {
            if (str_contains($lower, $token)) {
                $fail(__('validation.password_personal'));
                break;
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function normalizedTokens(): array
    {
        return array_values(array_unique(array_filter(
            array_map(
                static fn ($token) => mb_strtolower(trim((string) $token)),
                $this->forbiddenTokens
            ),
            static fn (string $token) => mb_strlen($token) >= 4
        )));
    }
}

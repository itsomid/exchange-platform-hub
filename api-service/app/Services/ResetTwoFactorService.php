<?php

namespace App\Services;

use App\Exceptions\Auth\ResetTwoFactor\TokenInvalidException;
use App\Mail\ResetTwoFactorMail;
use App\Models\TwoFactorResetToken;
use App\Repositories\Interfaces\UserRepositoryInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class ResetTwoFactorService
{
    public function __construct(private readonly UserRepositoryInterface $userRepository) {}

    public function requestDisable(string $email, string $userIp): void
    {
        $user = $this->userRepository->getUserByEmail($email);

        if (is_null($user) || empty($user->two_factor_secret)) {
            return;
        }

        if (TwoFactorResetToken::query()
            ->where('email', $email)
            ->where('created_at', '>', now()->subMinutes(config('auth.two-factor.reset-two-factor-expiration')))
            ->exists()) {
            return;
        }
        $rawToken = Str::random(64);
        $encryptedToken = Crypt::encryptString($rawToken.'|'.$userIp);

        TwoFactorResetToken::query()
            ->create([
                'email' => $email,
                'token' => hash('sha256', $rawToken),
            ]);

        //Send Email
        Mail::to($email)->send(new ResetTwoFactorMail($encryptedToken));
    }

    public function disable(string $email, string $encryptedToken, string $ip): void
    {
        // Never decrypt() here: it unserializes, so whoever knows APP_KEY can run code on the server.
        try {
            [$rawToken, $tokenIp] = explode('|', Crypt::decryptString($encryptedToken), 2) + [1 => null];
        } catch (DecryptException) {
            throw new TokenInvalidException;
        }

        $hashedToken = hash('sha256', $rawToken);
        $record = TwoFactorResetToken::query()->where('token', $hashedToken)->first();

        if ($tokenIp !== $ip || ! $record || now()->diffInMinutes($record->created_at) > config('auth.two-factor.reset-two-factor-expiration') || $record->email !== $email) {
            throw new TokenInvalidException;
        }

        $user = $this->userRepository->getUserByEmail($email);
        $user->two_factor_secret = null;
        $user->save();

        $record->delete();
    }
}

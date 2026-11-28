<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Auth\DTO\GenerateTokenRequestDTO;
use App\Services\Auth\DTO\GenerateTokenResponseDTO;
use App\Services\Auth\DTO\RevokeAllSessionRequestDTO;
use Laravel\Sanctum\PersonalAccessToken;

class AccessTokenService
{
    /** Generate access token with Sanctum
     */
    public function generateToken(GenerateTokenRequestDTO $requestDTO): GenerateTokenResponseDTO
    {
        $user = $requestDTO->getUser();

        $tokenObject = $user->createToken(
            name: $requestDTO->getTokenName(),
            expiresAt: $requestDTO->getExpirationDate() ?? now()->addMinutes((int) config('sanctum.expiration'))
        );
        // Update token details with IP and user agent
        $tokenObject->accessToken->ip = $requestDTO->getIpAddress();
        $tokenObject->accessToken->user_agent = $requestDTO->getUserAgent();
        $tokenObject->accessToken->save();

        return resolve(GenerateTokenResponseDTO::class)
            ->setToken($tokenObject->plainTextToken);
    }

    /**
     * Revoke All Sessions
     */
    public function revokeAllSession(RevokeAllSessionRequestDTO $DTO): void
    {
        $userModel = $DTO->getUser();
        $userModel->tokens()->delete();
    }

    public function revokeCurrentToken(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }

    public function revokeToken(User $user, int $tokenId): bool
    {
        return $user->tokens()->whereKey($tokenId)->delete() > 0;
    }

    public function revokeOtherTokens(User $user): void
    {
        $current = $user->currentAccessToken();
        $tokens = $user->tokens();

        if ($current instanceof PersonalAccessToken) {
            $tokens->whereKeyNot($current->id);
        }

        $tokens->delete();
    }
}

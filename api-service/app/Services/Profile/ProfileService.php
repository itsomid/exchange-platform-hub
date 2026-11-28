<?php

namespace App\Services\Profile;

use App\Exceptions\User\OldPasswordNotMatchedNewPasswordException;
use App\Repositories\Interfaces\UserRepositoryInterface;
use App\Services\Profile\DTO\UserActiveSessionsResponseDTO;
use App\Utils\LocationFinder;
use App\Utils\UserAgent;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

readonly class ProfileService
{
    public function __construct(private UserRepositoryInterface $userRepository) {}

    public function changePassword(ChangePasswordRequestDTO $requestDTO): void
    {
        $user = $this->userRepository->getUserById($requestDTO->getUserId());

        if (! Hash::check($requestDTO->getOldPassword(), $user->password)) {
            throw new OldPasswordNotMatchedNewPasswordException;
        }

        $this->userRepository->updateUser(
            $requestDTO->getUserId(),
            [
                'password' => Hash::make($requestDTO->getNewPassword()),
            ]
        );

        event(new PasswordReset($user));
    }

    public function updateProfile(UserUpdateProfileRequestDTO $requestDTO): void
    {
        $this->userRepository->updateUser($requestDTO->getUserId(), [
            'first_name' => $requestDTO->getFirstName(),
            'last_name' => $requestDTO->getLastName(),
            'mobile' => $requestDTO->getMobile(),
            'national_code' => $requestDTO->getNationalCode(),
        ]);
    }

    public function getActiveSessions(int $userId, ?int $currentTokenId = null): array
    {
        $user = $this->userRepository->getUserById($userId);

        return $user->tokens->map(function (PersonalAccessToken $token) use ($currentTokenId) {
            $userAgent = new UserAgent((string) ($token->user_agent ?? ''));
            $ip = (string) ($token->ip ?? '');

            return resolve(UserActiveSessionsResponseDTO::class)
                ->setId($token->id)
                ->setName((string) ($token->name ?? ''))
                ->setLoginAt($token->created_at)
                ->setLastUsedAt($token->last_used_at)
                ->setExpiresAt($token->expires_at)
                ->setLocation($ip !== '' ? (new LocationFinder)->getCountryAndCity($ip) : '')
                ->setPlatform($userAgent->getPlatform())
                ->setBrowser($userAgent->getBrowser())
                ->setIp($ip)
                ->setIsActive($token->expires_at === null || $token->expires_at->isFuture())
                ->setIsCurrent($currentTokenId !== null && $token->id === $currentTokenId);
        })->toArray();
    }
}

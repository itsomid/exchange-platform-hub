<?php

namespace App\Services\Profile\DTO;

use Carbon\Carbon;

class UserActiveSessionsResponseDTO
{
    private int $id;

    private Carbon $loginAt;

    private string $location;

    private string $browser;

    private string $platform;

    private string $ip;

    private bool $isActive;

    private ?Carbon $lastUsedAt = null;

    private ?Carbon $expiresAt = null;

    private string $name = '';

    private bool $isCurrent = false;

    public function setId(int $id): UserActiveSessionsResponseDTO
    {
        $this->id = $id;

        return $this;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setLoginAt(Carbon $loginAt): UserActiveSessionsResponseDTO
    {
        $this->loginAt = $loginAt;

        return $this;
    }

    public function getLoginAt(): Carbon
    {
        return $this->loginAt;
    }

    public function setLocation(string $location): UserActiveSessionsResponseDTO
    {
        $this->location = $location;

        return $this;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function setBrowser(string $browser): UserActiveSessionsResponseDTO
    {
        $this->browser = $browser;

        return $this;
    }

    public function getBrowser(): string
    {
        return $this->browser;
    }

    public function setIp(string $ip): UserActiveSessionsResponseDTO
    {
        $this->ip = $ip;

        return $this;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    public function setIsActive(bool $isActive): UserActiveSessionsResponseDTO
    {
        $this->isActive = $isActive;

        return $this;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function setLastUsedAt(?Carbon $lastUsedAt): UserActiveSessionsResponseDTO
    {
        $this->lastUsedAt = $lastUsedAt;

        return $this;
    }

    public function getLastUsedAt(): ?Carbon
    {
        return $this->lastUsedAt;
    }

    public function setExpiresAt(?Carbon $expiresAt): UserActiveSessionsResponseDTO
    {
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function getExpiresAt(): ?Carbon
    {
        return $this->expiresAt;
    }

    public function setName(string $name): UserActiveSessionsResponseDTO
    {
        $this->name = $name;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setIsCurrent(bool $isCurrent): UserActiveSessionsResponseDTO
    {
        $this->isCurrent = $isCurrent;

        return $this;
    }

    public function getIsCurrent(): bool
    {
        return $this->isCurrent;
    }

    public function setPlatform(string $platform): UserActiveSessionsResponseDTO
    {
        $this->platform = $platform;

        return $this;
    }

    public function getPlatform(): string
    {
        return $this->platform;
    }
}

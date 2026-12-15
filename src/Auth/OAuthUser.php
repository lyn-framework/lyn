<?php

declare(strict_types=1);

namespace Lyn\Auth;

/**
 * Normalized user profile returned by `Lyn\Auth\OAuth::handleCallback()`.
 */
final readonly class OAuthUser
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public string $provider,
        public string $id,
        public ?string $email,
        public ?string $name,
        public ?string $avatar,
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?int $expiresIn = null,
        public array $raw = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'avatar' => $this->avatar,
            'expiresIn' => $this->expiresIn,
        ];
    }
}

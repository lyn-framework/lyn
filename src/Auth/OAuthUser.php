<?php

declare(strict_types=1);

namespace Lyn\Auth;

/**
 * Normalized user profile returned by `Lyn\Auth\OAuth::handleCallback()`.
 *
 * $email is an address the provider vouches for (verified), or null. An address the provider gave but didn't
 * verify is $unverifiedEmail: fine to show or prefill, never to find an account by, because anyone can put
 * someone else's address on their own GitHub, Microsoft or Discord account. Find accounts by
 * ($provider, $id), and by $email only to link a new provider to an existing account.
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
        public ?string $unverifiedEmail = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'id' => $this->id,
            'email' => $this->email,
            'unverifiedEmail' => $this->unverifiedEmail,
            'name' => $this->name,
            'avatar' => $this->avatar,
            'expiresIn' => $this->expiresIn,
        ];
    }
}

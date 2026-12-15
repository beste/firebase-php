<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use SensitiveParameter;

/**
 * @internal
 */
final class SignInWithRefreshToken implements IsTenantAware, SignIn
{
    use HasTenantId;

    private function __construct(#[SensitiveParameter] private readonly string $refreshToken)
    {
    }

    public static function fromValue(#[SensitiveParameter] string $refreshToken): self
    {
        return new self($refreshToken);
    }

    public function refreshToken(): string
    {
        return $this->refreshToken;
    }
}

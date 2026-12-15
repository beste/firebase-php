<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use SensitiveParameter;

/**
 * @internal
 */
final class SignInWithCustomToken implements IsTenantAware, SignIn
{
    use HasTenantId;

    private function __construct(#[SensitiveParameter] private readonly string $customToken)
    {
    }

    public static function fromValue(#[SensitiveParameter] string $customToken): self
    {
        return new self($customToken);
    }

    public function customToken(): string
    {
        return $this->customToken;
    }
}

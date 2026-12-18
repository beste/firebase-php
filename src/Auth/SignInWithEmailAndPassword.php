<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use SensitiveParameter;

/**
 * @internal
 */
final class SignInWithEmailAndPassword implements IsTenantAware, SignIn
{
    use HasTenantId;

    private function __construct(private readonly string $email, #[SensitiveParameter] private readonly string $clearTextPassword)
    {
    }

    public static function fromValues(string $email, #[SensitiveParameter] string $clearTextPassword): self
    {
        return new self($email, $clearTextPassword);
    }

    public function email(): string
    {
        return $this->email;
    }

    public function clearTextPassword(): string
    {
        return $this->clearTextPassword;
    }
}

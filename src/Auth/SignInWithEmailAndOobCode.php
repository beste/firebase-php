<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use SensitiveParameter;

/**
 * @internal
 */
final class SignInWithEmailAndOobCode implements IsTenantAware, SignIn
{
    use HasTenantId;

    private function __construct(private readonly string $email, #[SensitiveParameter] private readonly string $oobCode)
    {
    }

    public static function fromValues(string $email, #[SensitiveParameter] string $oobCode): self
    {
        return new self($email, $oobCode);
    }

    public function email(): string
    {
        return $this->email;
    }

    public function oobCode(): string
    {
        return $this->oobCode;
    }
}

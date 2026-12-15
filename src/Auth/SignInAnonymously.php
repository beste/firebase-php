<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

/**
 * @internal
 */
final class SignInAnonymously implements SignIn
{
    use HasTenantId;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

/** @internal */
trait HasTenantId
{
    private ?string $tenantId = null;

    public function withTenantId(string $tenantId): self
    {
        $action = clone $this;
        $action->tenantId = $tenantId;

        return $action;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }
}

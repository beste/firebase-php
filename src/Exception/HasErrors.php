<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

/**
 * @internal
 */
trait HasErrors
{
    /**
     * @var array<mixed>
     */
    protected array $errors = [];

    /**
     * @return array<mixed>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @internal
     *
     * @param array<mixed> $errors
     */
    public function withErrors(array $errors): static
    {
        $new = new static(message: $this->getMessage(), previous: $this->getPrevious());
        $new->errors = $errors;

        return $new;
    }
}

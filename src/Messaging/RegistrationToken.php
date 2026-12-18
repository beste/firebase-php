<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Stringable;

final readonly class RegistrationToken implements JsonSerializable, Stringable
{
    use HasTargetValue;

    /**
     * @param non-empty-string $value
     */
    public static function fromValue(string $value): self
    {
        return new self($value);
    }
}

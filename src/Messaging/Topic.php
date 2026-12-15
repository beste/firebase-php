<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Stringable;

use function preg_match;
use function preg_replace;
use function sprintf;
use function trim;

final readonly class Topic implements JsonSerializable, Stringable
{
    use HasTargetValue;

    /**
     * @param non-empty-string $value
     */
    public static function fromValue(string $value): self
    {
        $value = trim((string) preg_replace('@^/topic/@', '', $value), '/');

        if ($value === '') {
            throw new InvalidArgument('The topic name cannot be empty');
        }

        $check = preg_match('/[^a-zA-Z0-9-_.~]$/', $value);

        if ($check !== false && $check > 0) {
            throw new InvalidArgument(sprintf('Malformed topic name "%s".', $value));
        }

        return new self($value);
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Stringable;

use function sprintf;
use function str_replace;
use function strtolower;
use function substr_count;

final readonly class Condition implements JsonSerializable, Stringable
{
    use HasTargetValue;

    /**
     * @param non-empty-string $value
     */
    public static function fromValue(string $value): self
    {
        $value = str_replace('"', "'", $value);

        if ((substr_count($value, "'") % 2) !== 0) {
            throw new InvalidArgument(sprintf('The condition "%s" contains an uneven amount of quotes.', $value));
        }

        if (substr_count(strtolower($value), 'in topics') > 5) {
            throw new InvalidArgument(sprintf('The condition "%s" contains more than 5 topics.', $value));
        }

        return new self($value);
    }
}

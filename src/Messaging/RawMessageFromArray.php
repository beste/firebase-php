<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Kreait\Firebase\Util;

final readonly class RawMessageFromArray implements Message
{
    /**
     * @param array<mixed> $data
     */
    public function __construct(private array $data)
    {
    }

    /**
     * @return array<mixed>
     */
    public function jsonSerialize(): array
    {
        return Util::decodeJson(Util::encodeJson($this->data));
    }
}

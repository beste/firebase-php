<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Kreait\Firebase\Util;
use stdClass;

use function is_array;

/**
 * @internal
 */
final readonly class MessageSnapshot implements Message
{
    /**
     * @param array<mixed> $payload
     */
    public function __construct(private array $payload)
    {
    }

    /**
     * @return array<mixed>|stdClass
     */
    public function jsonSerialize(): array|stdClass
    {
        return Util::jsonObject(self::copyFields($this->payload));
    }

    /**
     * @param array<mixed>|stdClass $value
     *
     * @return array<mixed>|stdClass
     */
    private static function copyValue(array|stdClass $value): array|stdClass
    {
        $fields = self::copyFields((array) $value);

        // Keep array access unless PHP would encode a JSON object as a list.
        return $value instanceof stdClass ? Util::jsonObject($fields) : $fields;
    }

    /**
     * @param array<mixed> $fields
     *
     * @return array<mixed>
     */
    private static function copyFields(array $fields): array
    {
        foreach ($fields as $key => $field) {
            if (is_array($field) || $field instanceof stdClass) {
                $fields[$key] = self::copyValue($field);
            }
        }

        return $fields;
    }
}

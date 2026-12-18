<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use stdClass;

use function array_is_list;
use function is_array;

/** @internal */
final readonly class MessageSnapshot implements Message
{
    /** @param array<mixed>|stdClass $payload */
    public function __construct(private array|stdClass $payload)
    {
    }

    /** @return array<mixed>|stdClass */
    public function jsonSerialize(): array|stdClass
    {
        return self::copyFields($this->payload);
    }

    /**
     * @param array<mixed>|stdClass $value
     * @return array<mixed>|stdClass
     */
    private static function copyFields(array|stdClass $value): array|stdClass
    {
        $fields = (array) $value;
        foreach ($fields as $key => $field) {
            if (is_array($field) || $field instanceof stdClass) {
                $fields[$key] = self::copyFields($field);
            }
        }

        // Keep array access unless PHP would encode a JSON object as a list.
        return $value instanceof stdClass && array_is_list($fields) ? (object) $fields : $fields;
    }
}

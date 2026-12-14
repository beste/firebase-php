<?php

declare(strict_types=1);

namespace Kreait\Firebase\Util;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Stringable;
use Throwable;

use function ctype_digit;
use function get_debug_type;
use function is_bool;
use function is_scalar;
use function preg_match;
use function sprintf;
use function strlen;
use function time;

/**
 * @internal
 */
final class DT
{
    public static function toUTCDateTimeImmutable(mixed $value): DateTimeImmutable
    {
        static $utc = null;
        $utc ??= new DateTimeZone('UTC');

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)->setTimezone($utc);
        }

        if ($value === null || $value === 0 || is_bool($value)) {
            return (new DateTimeImmutable('@0'))->setTimezone($utc);
        }

        if (!is_scalar($value) && !$value instanceof Stringable) {
            $type = get_debug_type($value);

            throw new InvalidArgumentException("This {$type} cannot be parsed to a DateTime value");
        }

        $value = (string) $value;

        if (ctype_digit($value)) {
            $now = time();
            $length = strlen($value);

            // Seconds
            if ($value === '0' || $length === strlen((string) $now)) {
                $result = DateTimeImmutable::createFromFormat('U', $value);

                if ($result instanceof DateTimeImmutable) {
                    return $result->setTimezone($utc);
                }
            }

            // Milliseconds
            if ($length === strlen((string) ($now * 1000))) {
                $result = DateTimeImmutable::createFromFormat('U.u', sprintf('%F', (float) $value / 1000));

                if ($result instanceof DateTimeImmutable) {
                    return $result->setTimezone($utc);
                }
            }
        }

        // microtime
        if (preg_match('@(?P<msec>^0?\.\d+) (?P<sec>\d+)$@', $value, $matches) === 1) {
            $timestamp = (float) $matches['sec'] + (float) $matches['msec'];
            $result = DateTimeImmutable::createFromFormat('U.u', sprintf('%F', $timestamp));

            if ($result instanceof DateTimeImmutable) {
                return $result->setTimezone($utc);
            }
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone($utc);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage());
        }
    }
}

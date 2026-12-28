<?php

declare(strict_types=1);

namespace Kreait\Firebase\Util;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Stringable;
use Throwable;

use function get_debug_type;
use function is_bool;
use function is_scalar;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_pad;
use function str_starts_with;
use function strlen;
use function substr;

use const STR_PAD_LEFT;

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

        if ($value === null || is_bool($value)) {
            return (new DateTimeImmutable('@0'))->setTimezone($utc);
        }

        if (!is_scalar($value) && !$value instanceof Stringable) {
            $type = get_debug_type($value);

            throw new InvalidArgumentException("This {$type} cannot be parsed to a DateTime value");
        }

        $value = (string) $value;

        if (preg_match('/^-?\d+$/D', $value) === 1) {
            $compactDate = self::parseCompactDate($value, $utc);
            if ($compactDate instanceof DateTimeImmutable) {
                return $compactDate;
            }

            $parsed = self::fromUnixTimestamp($value, $utc);
            if ($parsed instanceof DateTimeImmutable) {
                return $parsed;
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

    private static function parseCompactDate(string $value, DateTimeZone $utc): ?DateTimeImmutable
    {
        $format = match (strlen($value)) {
            8 => 'Ymd',
            12 => 'YmdHi',
            14 => 'YmdHis',
            default => null,
        };

        if ($format === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, $utc);

        if ($date instanceof DateTimeImmutable && $date->format($format) === $value) {
            return $date;
        }

        return null;
    }

    private static function fromUnixTimestamp(string $value, DateTimeZone $utc): ?DateTimeImmutable
    {
        $isNegative = str_starts_with($value, '-');
        $digits = ltrim($isNegative ? substr($value, 1) : $value, '0');

        if ($digits === '') {
            $result = DateTimeImmutable::createFromFormat('U', '0');

            return $result instanceof DateTimeImmutable ? $result->setTimezone($utc) : null;
        }

        // 12+ significant digits (>= 100_000_000_000) or 13-digit fixed-width
        // non-negative values are treated as Unix milliseconds
        // (100_000_000_000 ms = 1973-03-03 UTC; as seconds it would be year 5138).
        if (strlen($digits) >= 12 || (!$isNegative && strlen($value) === 13)) {
            $padded = str_pad($digits, 4, '0', STR_PAD_LEFT);
            $seconds = substr($padded, 0, -3);
            $milliseconds = (int) substr($padded, -3);

            if ($isNegative && $milliseconds > 0) {
                $seconds = self::incrementUnsignedDecimal($seconds);
                $milliseconds = 1000 - $milliseconds;
            }

            $signedSeconds = $isNegative ? '-'.$seconds : $seconds;
            $result = DateTimeImmutable::createFromFormat('U.u', sprintf('%s.%03d000', $signedSeconds, $milliseconds));

            return $result instanceof DateTimeImmutable ? $result->setTimezone($utc) : null;
        }

        $signedSeconds = $isNegative ? '-'.$digits : $digits;
        $result = DateTimeImmutable::createFromFormat('U', $signedSeconds);

        return $result instanceof DateTimeImmutable ? $result->setTimezone($utc) : null;
    }

    private static function incrementUnsignedDecimal(string $digits): string
    {
        for ($index = strlen($digits) - 1; $index >= 0; --$index) {
            if ($digits[$index] !== '9') {
                $digits[$index] = (string) ((int) $digits[$index] + 1);

                return $digits;
            }

            $digits[$index] = '0';
        }

        return '1'.$digits;
    }
}

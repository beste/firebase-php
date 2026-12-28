<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Util;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Iterator;
use Kreait\Firebase\Util\DT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

use function microtime;
use function time;

/**
 * @internal
 */
final class DTTest extends TestCase
{
    #[DataProvider('validFixedValues')]
    public function testConvertWithFixedValues(string $expected, mixed $value): void
    {
        $dt = DT::toUTCDateTimeImmutable($value);

        $this->assertSame($expected, $dt->format('U.u'));
        $this->assertSame('UTC', $dt->getTimezone()->getName());
    }

    #[DataProvider('validVariableValues')]
    public function testConvertWithVariableValues(mixed $value): void
    {
        $dt = DT::toUTCDateTimeImmutable($value);

        $this->assertSame('UTC', $dt->getTimezone()->getName());
    }

    #[DataProvider('invalidValues')]
    public function testConvertInvalid(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        DT::toUTCDateTimeImmutable($value);
    }

    /**
     * @return Iterator<array<int, (DateTimeImmutable | int | string)>>
     */
    public static function validFixedValues(): Iterator
    {
        yield 'seconds' => ['1234567890.000000', 1_234_567_890];
        yield 'seconds_pre_2001_int' => ['946684800.000000', 946_684_800];
        yield 'seconds_pre_2001_string' => ['946684800.000000', '946684800'];
        yield 'seconds_zero_padded' => ['946684800.000000', '0946684800'];
        yield 'seconds_zero_padded_zero' => ['0.000000', '0000'];
        yield 'seconds_small_positive' => ['86400.000000', 86_400];
        yield 'seconds_negative_one' => ['-1.000000', -1];
        yield 'seconds_negative_day' => ['-86400.000000', -86_400];
        yield 'seconds_negative_zero_padded' => ['-86400.000000', '-0086400'];
        yield 'seconds_negative_string' => ['-946684800.000000', '-946684800'];
        yield 'microtime_fixed' => ['1700000000.500000', '0.50000000 1700000000'];
        yield 'milliseconds_1' => ['1234567890.000000', 1_234_567_890_000];
        yield 'milliseconds_2' => ['1234567890.123000', 1_234_567_890_123];
        yield 'milliseconds_pre_2001_int' => ['946684800.000000', 946_684_800_000];
        yield 'milliseconds_pre_2001_string' => ['946684800.123000', '946684800123'];
        yield 'milliseconds_zero_padded' => ['946684800.123000', '0946684800123'];
        yield 'milliseconds_fixed_width_small' => ['1.000000', '0000000001000'];
        yield 'milliseconds_fixed_width_subsecond' => ['0.123000', '0000000000123'];
        yield 'milliseconds_fixed_width_zero' => ['0.000000', '0000000000000'];
        yield 'milliseconds_negative_whole' => ['-946684800.000000', -946_684_800_000];
        yield 'milliseconds_negative_fractional' => ['-946684801.877000', -946_684_800_123];
        yield 'milliseconds_negative_carry' => ['-1000000000.001000', '-999999999999'];
        yield 'milliseconds_negative_threshold' => ['-100000001.999000', '-100000000001'];
        yield 'compact_date_string' => ['1797638400.000000', '20261219'];
        yield 'compact_date_int' => ['1797638400.000000', 20_261_219];
        yield 'compact_datetime_ymdh_i' => ['1797683640.000000', '202612191234'];
        yield 'compact_datetime_ymdh_is' => ['1797683696.000000', '20261219123456'];
        yield 'compact_datetime_1999_ymdh_i' => ['946684740.000000', '199912312359'];
        yield 'compact_datetime_1999_ymdh_is' => ['946684799.000000', '19991231235959'];
        yield 'date_string' => ['345254400.000000', '10.12.1980'];
        yield 'timezone_1' => ['345328496.789012', '10.12.1980 12:34:56.789012 -08:00'];
        yield 'timezone_2' => ['345328496.789012', new DateTimeImmutable('10.12.1980 12:34:56.789012', new DateTimeZone('America/Los_Angeles'))];
    }

    /**
     * @return Iterator<array<int, (bool | DateTimeImmutable | int | string | null)>>
     */
    public static function validVariableValues(): Iterator
    {
        yield 'null' => [null];
        yield 'zero' => [0];
        yield 'zero_as_string' => ['0'];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'microtime' => [microtime()];
        yield 'time' => [time()];
        yield 'now in LA' => [new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles'))];
        yield 'now in Bangkok' => [new DateTimeImmutable('now', new DateTimeZone('Asia/Bangkok'))];
    }

    /**
     * @return Iterator<array<int, (stdClass | string)>>
     */
    public static function invalidValues(): Iterator
    {
        yield 'string' => ['foo'];
        yield 'microtime with trailing junk' => ['0.123456 1234567890abc'];
        yield 'object' => [new stdClass()];
    }
}

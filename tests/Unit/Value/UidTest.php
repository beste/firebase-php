<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Value;

use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Value\Uid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * @internal
 */
final class UidTest extends TestCase
{
    #[DataProvider('validValues')]
    public function testWithValidValue(string $uid): void
    {
        $this->assertSame($uid, Uid::fromString($uid)->value);
    }

    #[DataProvider('invalidValues')]
    public function testWithInvalidValue(string $uid): void
    {
        $this->expectException(InvalidArgumentException::class);
        Uid::fromString($uid);
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function validValues(): Iterator
    {
        yield 'uid' => ['uid'];
        yield 'max length' => [str_repeat('x', 128)];
    }

    /**
     * @return Iterator<array<int, lowercase-string>>
     */
    public static function invalidValues(): Iterator
    {
        yield 'empty string' => [''];
        yield 'too long' => [str_repeat('x', 129)];
    }
}

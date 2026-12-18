<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Iterator;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Messaging\Topic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class TopicTest extends TestCase
{
    #[DataProvider('valueProvider')]
    public function testFromValue(string $expected, string $value): void
    {
        $this->assertSame($expected, Topic::fromValue($value)->value());
    }

    #[DataProvider('invalidValueProvider')]
    public function testFromInvalidValue(string $value): void
    {
        $this->expectException(InvalidArgument::class);
        Topic::fromValue($value);
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function valueProvider(): Iterator
    {
        yield 'topics prefix' => ['news', '/topics/news'];
        yield 'percent' => ['a%', 'a%'];
        yield 'no slashes' => ['foo', 'foo'];
        yield 'leading slash' => ['foo', '/foo'];
        yield 'trailing slash' => ['foo', 'foo/'];
        yield 'with topic prefix' => ['foo', '/topic/foo'];
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function invalidValueProvider(): Iterator
    {
        yield 'leading space' => [' news'];
        yield 'middle space' => ['bad name'];
        yield 'trailing space' => ['news '];
        yield '$' => ['$'];
        yield 'ä' => ['ä'];
        yield 'é' => ['é'];
        yield '(empty)' => [''];
    }
}

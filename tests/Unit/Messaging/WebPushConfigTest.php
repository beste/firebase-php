<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Iterator;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Messaging\WebPushConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @phpstan-import-type WebPushConfigShape from WebPushConfig
 * @phpstan-import-type WebPushHeadersShape from WebPushConfig
 */
final class WebPushConfigTest extends TestCase
{
    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('validDataProvider')]
    public function testCreateFromValidPayload(array $data): void
    {
        $config = WebPushConfig::fromArray($data);

        $this->assertEqualsCanonicalizing($data, $config->jsonSerialize());
    }

    public function testItCanHaveAPriority(): void
    {
        $original = WebPushConfig::new();

        $veryLow = $original->withVeryLowUrgency();
        $this->assertNotSame($original, $veryLow);
        $this->assertSame('very-low', $veryLow->jsonSerialize()['headers']['Urgency'] ?? null);

        $low = $original->withLowUrgency();
        $this->assertNotSame($original, $low);
        $this->assertSame('low', $low->jsonSerialize()['headers']['Urgency'] ?? null);

        $normal = $original->withNormalUrgency();
        $this->assertNotSame($original, $normal);
        $this->assertSame('normal', $normal->jsonSerialize()['headers']['Urgency'] ?? null);

        $high = $original->withHighUrgency();
        $this->assertNotSame($original, $high);
        $this->assertSame('high', $high->jsonSerialize()['headers']['Urgency'] ?? null);
    }

    /**
     * @param WebPushHeadersShape $headers
     */
    #[DataProvider('validHeaders')]
    public function testItAcceptsValidHeaders(array $headers, ?string $expectedTtl): void
    {
        $config = WebPushConfig::fromArray(['headers' => $headers]);

        $this->assertSame($expectedTtl, $config->jsonSerialize()['headers']['TTL'] ?? null);
    }

    /**
     * @param array<string, mixed> $headers
     */
    #[DataProvider('invalidHeaders')]
    public function testItRejectsInvalidHeaders(array $headers): void
    {
        $this->expectException(InvalidArgument::class);

        // @phpstan-ignore argument.type
        WebPushConfig::fromArray(['headers' => $headers]);
    }

    public function testItFiltersNullTopLevelSectionsOnSerialize(): void
    {
        // @phpstan-ignore argument.type
        $config = WebPushConfig::fromArray([
            'headers' => null,
            'notification' => ['title' => 'Hello'],
        ]);

        $this->assertSame(['notification' => ['title' => 'Hello']], $config->jsonSerialize());
    }

    /**
     * @return iterable<array<WebPushConfigShape>>
     */
    public static function validDataProvider(): iterable
    {
        yield 'full_config' => [
            [
                'headers' => [
                    'Urgency' => 'normal',
                ],
                'notification' => [
                    'title' => '$GOOGLE up 1.43% on the day',
                    'body' => '$GOOGLE gained 11.80 points to close at 835.67, up 1.43% on the day.',
                    'icon' => 'https://my-server.example/icon.png',
                ],
            ],
        ];
    }

    /**
     * @return Iterator<string, array{WebPushHeadersShape, ?string}>
     */
    public static function validHeaders(): Iterator
    {
        yield 'positive int ttl' => [['TTL' => 1], '1'];
        yield 'positive string ttl' => [['TTL' => '1'], '1'];
        yield 'null (#719)' => [['TTL' => null], null];
    }

    /**
     * @return Iterator<string, array{array<string, mixed>}>
     */
    public static function invalidHeaders(): Iterator
    {
        yield 'negative int ttl' => [['TTL' => -1]];
        yield 'negative string ttl' => [['TTL' => '-1']];
        yield 'zero int ttl' => [['TTL' => 0]];
        yield 'zero string ttl' => [['TTL' => '0']];
        yield 'trailing junk ttl' => [['TTL' => '1abc']];
        yield 'trailing newline ttl' => [['TTL' => "1\n"]];
        yield 'float ttl' => [['TTL' => 1.5]];
        yield 'bool ttl' => [['TTL' => true]];
        yield 'unsupported urgency' => [['Urgency' => 'unsupported']];
    }
}

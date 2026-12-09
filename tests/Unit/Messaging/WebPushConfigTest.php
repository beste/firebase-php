<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Iterator;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Messaging\WebPushConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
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
    #[DoesNotPerformAssertions]
    #[DataProvider('validHeaders')]
    public function testItAcceptsValidHeaders(array $headers): void
    {
        WebPushConfig::fromArray(['headers' => $headers]);
    }

    /**
     * @param WebPushHeadersShape $headers
     */
    #[DataProvider('invalidHeaders')]
    public function testItRejectsInvalidHeaders(array $headers): void
    {
        $this->expectException(InvalidArgument::class);

        WebPushConfig::fromArray(['headers' => $headers]);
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
     * @return Iterator<array<array<int, array<string, mixed>>, mixed>>
     */
    public static function validHeaders(): Iterator
    {
        yield 'positive int ttl' => [['TTL' => 1]];
        yield 'positive string ttl' => [['TTL' => '1']];
        yield 'null (#719)' => [['TTL' => null]];
    }

    /**
     * @return Iterator<(array<int, array<string, int>> | array<int, array<string, string>>)>
     */
    public static function invalidHeaders(): Iterator
    {
        yield 'negative int ttl' => [['TTL' => -1]];
        yield 'negative string ttl' => [['TTL' => '-1']];
        yield 'zero int ttl' => [['TTL' => 0]];
        yield 'zero string ttl' => [['TTL' => '0']];
        yield 'trailing junk ttl' => [['TTL' => '1abc']];
        yield 'unsupported urgency' => [['Urgency' => 'unsupported']];
    }
}

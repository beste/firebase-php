<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Beste\Json;
use Iterator;
use Kreait\Firebase\Messaging\ApnsConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ApnsConfigTest extends TestCase
{
    public function testItIsEmptyWhenItIsEmpty(): void
    {
        $this->assertSame('[]', Json::encode(ApnsConfig::new()));
    }

    public function testItHasADefaultSound(): void
    {
        $config = ApnsConfig::fromArray([
            'payload' => [
                'aps' => [
                    'sound' => 'default',
                ],
            ],
        ]);

        $original = ApnsConfig::new();
        $modified = $original->withDefaultSound();

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    public function testItHasABadge(): void
    {
        $config = ApnsConfig::fromArray([
            'payload' => [
                'aps' => [
                    'badge' => 123,
                ],
            ],
        ]);

        $original = ApnsConfig::new();
        $modified = $original->withBadge(123);

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('validDataProvider')]
    public function testItCanBeCreatedFromAnArray(array $data): void
    {
        $this->assertJsonStringEqualsJsonString(
            Json::encode($data),
            Json::encode(ApnsConfig::fromArray($data)),
        );
    }

    public function testItCanBeGivenData(): void
    {
        $config = ApnsConfig::fromArray(['payload' => ['key' => 'value']]);

        $original = ApnsConfig::new();
        $modified = $original->withDataField('key', 'value');

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    public function testItCanHaveAnImmediatePriority(): void
    {
        $config = ApnsConfig::fromArray(['headers' => ['apns-priority' => '10']]);

        $original = ApnsConfig::new();
        $modified = $original->withImmediatePriority();

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    public function testItCanHaveAPowerConservingPriority(): void
    {
        $config = ApnsConfig::fromArray(['headers' => ['apns-priority' => '5']]);

        $original = ApnsConfig::new();
        $modified = $original->withPowerConservingPriority();

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    public function testItCanBeGivenALiveActivityTokenInsideAnArray(): void
    {
        $config = ApnsConfig::fromArray(['live_activity_token' => 'token']);

        $original = ApnsConfig::new();
        $modified = $original->withLiveActivityToken('token');

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    public function testItHasASubtitle(): void
    {
        $config = ApnsConfig::fromArray([
            'payload' => ['aps' => ['subtitle' => 'subtitle']],
        ]);

        $original = ApnsConfig::new();
        $modified = $original->withSubtitle('subtitle');

        $this->assertNotSame($original, $modified);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($config),
            Json::encode($modified),
        );
    }

    /**
     * @return Iterator<array<array<int, array<string, mixed>>, mixed>>
     */
    public static function validDataProvider(): Iterator
    {
        yield 'full_config' => [[
            'headers' => [
                'apns-priority' => '10',
            ],
            'payload' => [
                'aps' => [
                    'alert' => [
                        'title' => '$GOOGLE up 1.43% on the day',
                        'body' => '$GOOGLE gained 11.80 points to close at 835.67, up 1.43% on the day.',
                    ],
                    'badge' => 42,
                    'sound' => 'default',
                ],
            ],
            'live_activity_token' => 'token',
        ]];
    }
}

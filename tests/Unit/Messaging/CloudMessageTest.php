<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Messaging;

use Beste\Json;
use Iterator;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\FcmOptions;
use Kreait\Firebase\Messaging\MessageData;
use Kreait\Firebase\Messaging\MessageTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CloudMessageTest extends TestCase
{
    public function testEmptyMessage(): void
    {
        $this->assertSame('[]', Json::encode(CloudMessage::new()));
        $this->assertSame('[]', Json::encode(CloudMessage::fromArray([])));
    }

    public function testAnEmptyMessageHasNoTarget(): void
    {
        $message = CloudMessage::new();
        $payload = Json::decode(Json::encode($message), true);

        $this->assertArrayNotHasKey('token', $payload);
        $this->assertArrayNotHasKey('condition', $payload);
        $this->assertArrayNotHasKey('topic', $payload);
    }

    public function testFromArrayAcceptsConditionTarget(): void
    {
        $message = CloudMessage::fromArray(['condition' => "'a' in topics"]);
        $payload = Json::decode(Json::encode($message), true);

        $this->assertSame("'a' in topics", $payload['condition'] ?? null);
    }

    public function testWithChangedFcmOptions(): void
    {
        $originalOptions = FcmOptions::create();
        $options = $originalOptions->withAnalyticsLabel($label = 'my-label');
        $originalMessage = CloudMessage::new();
        $message = $originalMessage->withFcmOptions($options);

        $this->assertNotSame($originalOptions, $options);
        $this->assertNotSame($originalMessage, $message);

        $messageData = Json::decode(Json::encode($message), true);

        $this->assertArrayHasKey('fcm_options', $messageData);
        $this->assertArrayHasKey('analytics_label', $messageData['fcm_options']);
        $this->assertSame($label, $messageData['fcm_options']['analytics_label']);
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('multipleTargets')]
    public function testAMessageCanOnlyHaveOneTarget(array $data): void
    {
        $this->expectException(InvalidArgument::class);
        CloudMessage::fromArray($data);
    }

    public function testWithDefaultSounds(): void
    {
        $expected = [
            'android' => [
                'notification' => [
                    'sound' => 'default',
                ],
            ],
            'apns' => [
                'payload' => [
                    'aps' => [
                        'sound' => 'default',
                    ],
                ],
            ],
        ];

        $original = CloudMessage::new();
        $withSounds = $original->withDefaultSounds();

        $this->assertNotSame($original, $withSounds);
        $this->assertJsonStringEqualsJsonString(
            Json::encode($expected),
            Json::encode($withSounds->jsonSerialize()),
        );
    }

    public function testWithLowestPossiblePriority(): void
    {
        $original = CloudMessage::new();
        $message = $original->withLowestPossiblePriority();

        $this->assertNotSame($original, $message);

        $payload = Json::decode(Json::encode($message), true);

        $this->assertArrayHasKey('android', $payload);
        $this->assertArrayHasKey('priority', $payload['android']);
        $this->assertSame('normal', $payload['android']['priority']);

        $this->assertArrayHasKey('apns', $payload);
        $this->assertArrayHasKey('headers', $payload['apns']);
        $this->assertArrayHasKey('apns-priority', $payload['apns']['headers']);
        $this->assertSame('5', $payload['apns']['headers']['apns-priority']);

        $this->assertArrayHasKey('webpush', $payload);
        $this->assertArrayHasKey('headers', $payload['webpush']);
        $this->assertArrayHasKey('Urgency', $payload['webpush']['headers']);
        $this->assertSame('very-low', $payload['webpush']['headers']['Urgency']);
    }

    public function testWithHighestPossiblePriority(): void
    {
        $original = CloudMessage::new();
        $message = $original->withHighestPossiblePriority();

        $this->assertNotSame($original, $message);

        $payload = Json::decode(Json::encode($message), true);

        $this->assertArrayHasKey('android', $payload);
        $this->assertArrayHasKey('priority', $payload['android']);
        $this->assertSame('high', $payload['android']['priority']);

        $this->assertArrayHasKey('apns', $payload);
        $this->assertArrayHasKey('headers', $payload['apns']);
        $this->assertArrayHasKey('apns-priority', $payload['apns']['headers']);
        $this->assertSame('10', $payload['apns']['headers']['apns-priority']);

        $this->assertArrayHasKey('webpush', $payload);
        $this->assertArrayHasKey('headers', $payload['webpush']);
        $this->assertArrayHasKey('Urgency', $payload['webpush']['headers']);
        $this->assertSame('high', $payload['webpush']['headers']['Urgency']);
    }

    /**
     * @see https://github.com/beste/firebase-php/issues/768
     */
    public function testMessageDataCanBeSetWithAnObjectOrAnArray(): void
    {
        $data = ['key' => 'value'];

        $original = CloudMessage::new();
        $fromObject = $original->withData(MessageData::fromArray($data));
        $this->assertNotSame($original, $fromObject);
        $serializedFromObject = Json::decode(Json::encode($fromObject), true);

        $this->assertArrayHasKey('data', $serializedFromObject);
        $this->assertArrayHasKey('key', $serializedFromObject['data']);
        $this->assertSame('value', $serializedFromObject['data']['key']);

        $fromArray = CloudMessage::new()->withData($data);
        $serializedFromArray = Json::decode(Json::encode($fromArray), true);

        $this->assertArrayHasKey('data', $serializedFromArray);
        $this->assertArrayHasKey('key', $serializedFromArray['data']);
        $this->assertSame('value', $serializedFromArray['data']['key']);

        $this->assertSame($serializedFromObject, $serializedFromArray);
    }

    /**
     * @return Iterator<array<int, array<string, string>>>
     */
    public static function multipleTargets(): Iterator
    {
        yield 'condition and token' => [[
            MessageTarget::CONDITION => 'something',
            MessageTarget::TOKEN => 'something else',
        ]];
        yield 'condition and topic' => [[
            MessageTarget::CONDITION => 'something',
            MessageTarget::TOPIC => 'something else',
        ]];
        yield 'token and topic' => [[
            MessageTarget::TOKEN => 'something',
            MessageTarget::TOPIC => 'something else',
        ]];
        yield 'all of them' => [[
            MessageTarget::CONDITION => 'something',
            MessageTarget::TOKEN => 'something else',
            MessageTarget::TOPIC => 'something different',
        ]];
    }
}

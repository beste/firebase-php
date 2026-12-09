<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\RawMessageFromArray;
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\WebPushConfig;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Override;

use function bin2hex;
use function random_bytes;

/**
 * @internal
 */
final class MessagingTest extends IntegrationTestCase
{
    private static Messaging $messaging;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$messaging = self::$factory->createMessaging();
    }

    /**
     * @return array<string, mixed>
     */
    private function fullMessageData(): array
    {
        return [
            'notification' => [
                'title' => 'Notification title',
                'body' => 'Notification body',
                'image' => 'https://example.com/image.jpg',
            ],
            'data' => [
                'key_1' => 'Value 1',
                'key_2' => 'Value 2',
            ],
            'android' => [
                'ttl' => '3600s',
                'priority' => 'normal',
                'notification' => [
                    'title' => '$GOOGLE up 1.43% on the day',
                    'body' => '$GOOGLE gained 11.80 points to close at 835.67, up 1.43% on the day.',
                    'icon' => 'stock_ticker_update',
                    'color' => '#f45342',
                    'sound' => 'default',
                    'default_sound' => true,
                ],
                'fcm_options' => [
                    'analytics_label' => 'android-specific-analytics-label',
                ],
            ],
            'apns' => [
                'headers' => ['apns-priority' => '10'],
                'payload' => [
                    'aps' => [
                        'alert' => [
                            'title' => '$GOOGLE up 1.43% on the day',
                            'body' => '$GOOGLE gained 11.80 points to close at 835.67, up 1.43% on the day.',
                        ],
                        'sound' => 'default',
                        'badge' => 42,
                    ],
                ],
                'fcm_options' => [
                    'analytics_label' => 'apns-specific-analytics-label',
                ],
            ],
            'webpush' => [
                'headers' => ['Urgency' => 'normal'],
                'notification' => [
                    'title' => '$GOOGLE up 1.43% on the day',
                    'body' => '$GOOGLE gained 11.80 points to close at 835.67, up 1.43% on the day.',
                    'icon' => 'https://my-server.example/icon.png',
                ],
                'fcm_options' => [
                    'link' => 'https://my-server.example/path/to/target',
                ],
            ],
            'fcm_options' => [
                'analytics_label' => 'some-analytics-label',
            ],
        ];
    }

    public function testSendAndValidateMessages(): void
    {
        $validMessage = $this->fullMessageData();
        $validMessage['condition'] = "'dogs' in topics || 'cats' in topics";

        $this->assertArrayHasKey('name', self::$messaging->send($validMessage));
        $this->assertArrayHasKey('name', self::$messaging->send(new RawMessageFromArray($validMessage)));
        $this->assertArrayHasKey('name', self::$messaging->validate($validMessage));

        $invalidMessage = $this->fullMessageData();
        $invalidMessage['token'] = 'invalid-and-non-existing-device-token';

        try {
            self::$messaging->validate($invalidMessage);
            $this->fail('Expected InvalidMessage.');
        } catch (InvalidMessage) {
            // Expected
        }

        try {
            self::$messaging->send(['token' => self::$unknownToken]);
            $this->fail('Expected NotFound.');
        } catch (NotFound $e) {
            $this->assertNotSame([], $e->errors());
        }

        try {
            self::$messaging->getAppInstance('foo');
            $this->fail('Expected InvalidArgument for invalid token.');
        } catch (InvalidArgument) {
            // Expected
        }

        try {
            self::$messaging->getAppInstance(self::$unknownToken);
            $this->fail('Expected NotFound for unknown token.');
        } catch (NotFound $e) {
            $this->assertNotSame([], $e->errors());
        }
    }

    public function testSendAllMulticastAndValidateTokens(): void
    {
        $token = $this->getTestRegistrationToken();
        $topic = __FUNCTION__;
        $base = CloudMessage::new()->withNotification(['title' => 'Title', 'body' => 'Body']);

        // Send all message variants in a single concurrent batch
        $allReport = self::$messaging->sendAll([
            $base->withToken($token),
            $base->withTopic($topic),
            $base->withCondition("'{$topic}' in topics"),
            CloudMessage::new()->withData([])->withToken($token), // issue #591
            CloudMessage::new()->withWebPushConfig(WebPushConfig::fromArray(['notification' => ['title' => '']]))->withToken($token),
            $base->withToken('invalid_token'),
            new RawMessageFromArray(['invalid' => 'message']),
        ]);

        $this->assertCount(5, $allReport->successes());
        $this->assertCount(2, $allReport->failures());

        // Multicast with valid + invalid token
        $multicast = self::$messaging->sendMulticast(CloudMessage::new(), [$token, 'invalid']);
        $this->assertCount(2, $multicast);
        $this->assertTrue($multicast->hasFailures());
        $this->assertCount(1, $multicast->successes());
        $this->assertCount(1, $multicast->failures());
        $this->assertSame(['invalid'], $multicast->invalidTokens());

        $success = $multicast->successes()->getItems()[0];
        $this->assertSame($token, $success->target()->value());
        $this->assertArrayHasKey('name', $success->result() ?? []);

        $failure = $multicast->failures()->getItems()[0];
        $this->assertSame('invalid', $failure->target()->value());
        $this->assertTrue($failure->messageWasInvalid());
        $this->assertInstanceOf(MessagingException::class, $failure->error());

        // Validate registration tokens
        $validation = self::$messaging->validateRegistrationTokens([$token, 'invalid']);
        $this->assertSame([$token], $validation['valid']);
        $this->assertSame(['invalid'], $validation['invalid']);
    }

    public function testTopicSubscriptionsAndAppInstance(): void
    {
        $token = $this->getTestRegistrationToken();
        $firstTopic = bin2hex(random_bytes(5)).'_1';
        $secondTopic = bin2hex(random_bytes(5)).'_2';
        $thirdTopic = bin2hex(random_bytes(5)).'_3';

        try {
            $this->assertSame(
                [$firstTopic => [$token => 'OK']],
                self::$messaging->subscribeToTopic($firstTopic, RegistrationToken::fromValue($token)),
            );
            $this->assertEqualsCanonicalizing(
                [$secondTopic => [$token => 'OK'], $thirdTopic => [$token => 'OK']],
                self::$messaging->subscribeToTopics([$secondTopic, $thirdTopic], $token),
            );

            $this->assertTopicSubscriptionsEventuallyMatch($token, [
                $firstTopic => true,
                $secondTopic => true,
                $thirdTopic => true,
            ]);

            $this->assertSame(
                [$firstTopic => [$token => 'OK']],
                self::$messaging->unsubscribeFromTopic($firstTopic, $token),
            );
            $this->assertSame(
                [$secondTopic => [$token => 'OK']],
                self::$messaging->unsubscribeFromTopics([$secondTopic], $token),
            );
        } finally {
            self::$messaging->unsubscribeFromAllTopics($token);
        }

        $this->assertTopicSubscriptionsEventuallyMatch($token, [
            $firstTopic => false,
            $secondTopic => false,
            $thirdTopic => false,
        ]);
    }

    /**
     * @param non-empty-string $registrationToken
     * @param array<non-empty-string, bool> $expectedSubscriptions
     */
    private function assertTopicSubscriptionsEventuallyMatch(string $registrationToken, array $expectedSubscriptions): void
    {
        $this->assertEventually(
            static function () use ($registrationToken, $expectedSubscriptions): bool {
                $appInstance = self::$messaging->getAppInstance($registrationToken);

                foreach ($expectedSubscriptions as $topic => $expected) {
                    if ($appInstance->isSubscribedToTopic($topic) !== $expected) {
                        return false;
                    }
                }

                return true;
            },
            10,
            'Topic subscriptions did not reach their expected state within 10 seconds.',
        );
    }
}

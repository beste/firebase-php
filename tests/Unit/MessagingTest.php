<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Clock\FrozenClock;
use Beste\Json;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Messaging\ApiClient;
use Kreait\Firebase\Messaging\AppInstance;
use Kreait\Firebase\Messaging\AppInstanceApiClient;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Event\MessagesSent;
use Kreait\Firebase\Messaging\Message;
use Kreait\Firebase\Messaging\RawMessageFromArray;
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\RequestFactory;
use Kreait\Firebase\Messaging\SendReport;
use Kreait\Firebase\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;
use TypeError;
use UnexpectedValueException;

use function array_fill;
use function array_keys;
use function array_map;
use function count;
use function ini_get;
use function ini_set;
use function max;
use function print_r;

/**
 * @internal
 */
final class MessagingTest extends TestCase
{
    public function testItDispatchesAnEventAfterSendingMessages(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public ?object $event = null;

            public function dispatch(object $event): object
            {
                return $this->event = $event;
            }
        };

        $messaging = $this->messagingWithResponses(
            new MockHandler([new Response(200, [], '{"name":"message-id"}')]),
            dispatcher: $dispatcher,
        );

        $report = $messaging->sendAll([CloudMessage::new()->withToken('token')], true);

        $this->assertInstanceOf(MessagesSent::class, $dispatcher->event);
        $this->assertSame($report, $dispatcher->event->report);
        $this->assertTrue($dispatcher->event->validateOnly);
    }

    #[DataProvider('invalidRegistrationTokens')]
    public function testGetAppInstanceRejectsInvalidRegistrationToken(string $token): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([], $requests);

        try {
            $messaging->getAppInstance($token); // @phpstan-ignore argument.type
            $this->fail('Expected InvalidArgument.');
        } catch (InvalidArgument) {
            $this->assertSame([], $requests);
        }
    }

    #[DataProvider('invalidRegistrationTokens')]
    public function testGetAppInstanceAsyncRejectsInvalidRegistrationTokenWithoutRequest(string $token): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler());
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $apiClient = new AppInstanceApiClient(new Client(['handler' => $stack]), new MessagingApiExceptionConverter());

        try {
            $apiClient->getAppInstanceAsync(RegistrationToken::fromValue($token))->wait(); // @phpstan-ignore argument.type
            $this->fail('Expected MessagingException.');
        } catch (MessagingException) {
            $this->assertSame([], $requests);
        }
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function invalidRegistrationTokens(): Iterator
    {
        yield 'current dot segment' => ['.'];
        yield 'parent dot segment' => ['..'];
        yield 'path traversal' => ['../other'];
        yield 'forward slash' => ['a/b'];
        yield 'query string' => ['token?details=false'];
        yield 'fragment' => ['token#fragment'];
        yield 'percent encoding' => ['%2e%2e'];
        yield 'leading invalid character' => ['!valid-token'];
        yield 'trailing invalid character' => ['valid-token!'];
        yield 'trailing newline' => ["valid-token\n"];
    }

    public function testClientSideValidationRejectsEmptyTargetsAndTokenLists(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler());

        foreach ([
            static fn(): mixed => $messaging->send([]),
            static fn(): mixed => $messaging->send(CloudMessage::new()),
            static fn(): mixed => $messaging->subscribeToTopic('topic', []),
            static fn(): mixed => $messaging->unsubscribeFromTopic('topic', []),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testMulticastAndTopicManagementHandleResponsesAndErrors(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(400, [], '{"error":{"status":"INVALID_ARGUMENT","message":"The registration token is not a valid FCM registration token"}}'),
            new Response(200, [], '{"results":[{},{"error":"NOT_FOUND"},{"unexpected":true}]}'),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
            new Response(404, [], '{"error":"No information found about this instance id."}'),
            new Response(400, [], '{"error":"InvalidToken"}'),
        ]));

        $report = $messaging->sendMulticast(CloudMessage::new(), ['valid', 'invalid']);
        $this->assertTrue($report->hasFailures());
        $this->assertFalse($report->successes()->hasFailures());
        $this->assertCount(1, $report->successes());
        $this->assertCount(1, $report->failures());
        $this->assertSame(['invalid'], $report->invalidTokens());

        $this->assertSame(
            ['news' => ['t1' => 'OK', 't2' => 'NOT_FOUND', 't3' => 'UNKNOWN']],
            $messaging->subscribeToTopic('news', ['t1', 't2', 't3']),
        );

        $unsub = $messaging->unsubscribeFromAllTopics('t1');
        $this->assertSame(['t1' => ['news']], $unsub);

        $appInstance = AppInstance::fromRawData(
            RegistrationToken::fromValue('t1'),
            ['rel' => ['topics' => ['news' => ['addDate' => '2026-01-01']]]],
        );
        $this->assertSame('t1', $appInstance->registrationToken()->value());
        $this->assertTrue($appInstance->isSubscribedToTopic('news'));
        $this->assertFalse($appInstance->isSubscribedToTopic('other'));
        $this->assertSame($appInstance->rawData(), $appInstance->jsonSerialize());

        try {
            $messaging->getAppInstance('missing_token');
            $this->fail('Expected NotFound.');
        } catch (NotFound) {
            // Expected
        }

        $this->expectException(InvalidArgument::class);
        $messaging->getAppInstance('bad_token');
    }

    /**
     * @param non-empty-string $expectedPushType
     * @param array<mixed> $messageData
     */
    #[DataProvider('provideApnsDefaultCases')]
    public function testItSetsApnsDefaultsWhenSending(string $expectedPushType, bool $expectContentAvailable, array $messageData): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([new Response(200, [], '{"name":"projects/p/messages/1"}')], $requests);

        $messaging->send(CloudMessage::fromArray(['topic' => 'test', ...$messageData]));

        $this->assertCount(1, $requests);
        $body = Json::decode((string) $requests[0]->getBody(), true);
        $this->assertSame($expectedPushType, $body['message']['apns']['headers']['apns-push-type'] ?? null);

        if ($expectContentAvailable) {
            $this->assertSame(1, $body['message']['apns']['payload']['aps']['content-available'] ?? null);
        } else {
            $this->assertArrayNotHasKey('content-available', $body['message']['apns']['payload']['aps'] ?? []);
        }
    }

    public function testItLeavesApnsUntouchedWhenMessageHasNeitherNotificationNorData(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([new Response(200, [], '{"name":"projects/p/messages/1"}')], $requests);

        $messaging->send(CloudMessage::fromArray(['topic' => 'test']));

        $this->assertCount(1, $requests);
        $this->assertSame(['topic' => 'test'], Json::decode((string) $requests[0]->getBody(), true)['message']);
    }

    /**
     * @return Iterator<array{0: non-empty-string, 1: bool, 2: array<string, mixed>}>
     */
    public static function provideApnsDefaultCases(): Iterator
    {
        yield 'message data at root level -> background' => [
            'background',
            true,
            ['data' => ['key' => 'value']],
        ];

        yield 'message data at apns level -> background' => [
            'background',
            true,
            ['apns' => ['payload' => ['data' => ['key' => 'value']]]],
        ];

        yield 'both message and apns data -> background' => [
            'background',
            true,
            ['data' => ['key' => 'value'], 'apns' => ['payload' => ['data' => ['key' => 'value']]]],
        ];

        yield 'custom apns-push-type is preserved on background message' => [
            'voip',
            true,
            ['data' => ['key' => 'value'], 'apns' => ['headers' => ['apns-push-type' => 'voip']]],
        ];

        yield 'notification at root level -> alert' => [
            'alert',
            false,
            ['notification' => ['title' => 'Alert']],
        ];

        yield 'notification at apns level -> alert' => [
            'alert',
            false,
            ['apns' => ['payload' => ['aps' => ['alert' => ['title' => 'Alert']]]]],
        ];

        yield 'notification both at root and apns level -> alert' => [
            'alert',
            false,
            ['notification' => ['title' => 'Alert'], 'apns' => ['payload' => ['aps' => ['alert' => ['title' => 'Alert']]]]],
        ];

        yield 'data at root, notification at apns level -> alert' => [
            'alert',
            false,
            ['data' => ['key' => 'value'], 'apns' => ['payload' => ['aps' => ['alert' => ['title' => 'Alert']]]]],
        ];

        yield 'notification at root, data at apns level -> alert' => [
            'alert',
            false,
            ['notification' => ['title' => 'Alert'], 'apns' => ['payload' => ['data' => ['key' => 'value']]]],
        ];
    }

    public function testSendValidationAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"projects/p/messages/cond"}'),
            new Response(200, [], '{"name":"projects/p/messages/all"}'),
            new Response(200, [], '{"name":"projects/p/messages/mc"}'),
            new Response(200, [], '{"name":"projects/p/messages/apns"}'),
        ], $requests);

        $result = $messaging->send(['condition' => "'dogs' in topics"]);
        $this->assertSame(['name' => 'projects/p/messages/cond'], $result);
        $condBody = Json::decode((string) $requests[0]->getBody(), true);
        $this->assertSame("'dogs' in topics", $condBody['message']['condition'] ?? null);
        $this->assertArrayNotHasKey('validate_only', $condBody);

        $messaging->sendAll([CloudMessage::new()->withToken('t1')]);
        $this->assertArrayNotHasKey('validate_only', Json::decode((string) $requests[1]->getBody(), true));

        $messaging->sendMulticast(CloudMessage::new(), ['t1']);
        $this->assertArrayNotHasKey('validate_only', Json::decode((string) $requests[2]->getBody(), true));

        $messaging->send(CloudMessage::fromArray([
            'topic' => 'test',
            'apns' => ['payload' => ['aps' => (object) ['alert' => 'hello']]],
        ]));
        $apnsBody = Json::decode((string) $requests[3]->getBody(), true);
        $this->assertSame('alert', $apnsBody['message']['apns']['headers']['apns-push-type'] ?? null);

        $countBeforeErrors = count($requests);

        $invalidCases = [
            [InvalidArgumentException::class, static fn(): mixed => $messaging->send(['topic' => 'test', 'data' => ['from' => 'reserved']])],
            [TypeError::class, static fn(): mixed => $messaging->send(['topic' => 'test', 'notification' => ['title' => 123]])],
            [UnexpectedValueException::class, static fn(): mixed => $messaging->sendAll([
                CloudMessage::new()->withToken('valid')->withData(['k' => 'v']),
                CloudMessage::new()->withToken('valid')->withNotification(['title' => "\xFF"]),
            ])],
            [UnexpectedValueException::class, static fn(): mixed => $messaging->sendMulticast(CloudMessage::new()->withData(['k' => 'v']), ['valid', "\xFF"])],
            [InvalidArgument::class, static fn(): mixed => $messaging->sendAll([['token' => 'valid'], ['topic' => 'bad name']])],
            [InvalidArgument::class, static fn(): mixed => $messaging->sendAll([['token' => 'valid'], ['topic' => '']])],
            [InvalidArgument::class, static fn(): mixed => $messaging->sendAll([['token' => 'valid'], ['topic' => '/topics/']])],
            [InvalidArgument::class, static fn(): mixed => $messaging->sendAll([['token' => 'valid'], ['topic' => 123]])],
        ];

        foreach ($invalidCases as [$expectedClass, $call]) {
            try {
                $call();
                $this->fail('Expected '.$expectedClass);
            } catch (Throwable $e) {
                $this->assertInstanceOf($expectedClass, $e);
            }
        }

        $this->assertCount($countBeforeErrors, $requests);
    }

    public function testSendNormalizesTopicPrefixesInWirePayloadAndReports(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(200, [], '{"name":"projects/p/messages/2"}'),
            new Response(200, [], '{"name":"projects/p/messages/3"}'),
        ], $requests);

        $customMessage = new class implements Message {
            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    'topic' => '/topics/custom',
                    'data' => new stdClass(),
                ];
            }
        };

        $report = $messaging->sendAll([
            ['topic' => '/topics/news'],
            ['topic' => '/topic/alerts'],
            $customMessage,
        ], true);

        $this->assertCount(3, $requests);
        $this->assertSame('news', Json::decode((string) $requests[0]->getBody(), true)['message']['topic'] ?? null);
        $this->assertSame('alerts', Json::decode((string) $requests[1]->getBody(), true)['message']['topic'] ?? null);
        $this->assertSame('{"message":{"topic":"custom","data":{}},"validate_only":true}', (string) $requests[2]->getBody());

        $items = $report->getItems();
        $this->assertSame(['news', 'alerts', 'custom'], array_map(
            static fn(SendReport $item): string => $item->target()->value(),
            $items,
        ));
        $this->assertSame('news', Json::decode(Json::encode($items[0]->message()), true)['topic'] ?? null);
        $this->assertSame('alerts', Json::decode(Json::encode($items[1]->message()), true)['topic'] ?? null);
        $this->assertSame('{"topic":"custom","data":{}}', Json::encode($items[2]->message()));
    }

    public function testTopicAndAppInstanceRequestsSendExpectedEndpointsAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"results":[{}]}'),
            new ConnectException('network down', new Request('POST', '/iid/v1:batchAdd')),
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"rel":{"topics":{"sports":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
        ], $requests);

        $this->assertSame(
            ['news' => ['t1' => 'OK'], 'sports' => 'network down'],
            $messaging->subscribeToTopics(['news', 'sports'], ['t1']),
        );
        $this->assertSame('/iid/v1:batchAdd', $requests[0]->getUri()->getPath());
        $this->assertSame(
            ['to' => '/topics/news', 'registration_tokens' => ['t1']],
            Json::decode((string) $requests[0]->getBody(), true),
        );

        $this->assertSame(['news' => ['t1' => 'OK']], $messaging->unsubscribeFromTopic('news', 't1'));
        $this->assertSame('/iid/v1:batchRemove', $requests[2]->getUri()->getPath());
        $this->assertSame(
            ['to' => '/topics/news', 'registration_tokens' => ['t1']],
            Json::decode((string) $requests[2]->getBody(), true),
        );

        $unsubscribedAll = $messaging->unsubscribeFromAllTopics(['t1', 't2']);
        $this->assertSame(['t1' => ['news'], 't2' => ['sports']], $unsubscribedAll);
        $this->assertSame('/iid/t1?details=true', (string) $requests[3]->getUri());
        $this->assertSame('/iid/t2?details=true', (string) $requests[4]->getUri());

        $instance = $messaging->getAppInstance('valid_token');
        $this->assertSame('valid_token', $instance->registrationToken()->value());
        $this->assertSame('/iid/valid_token?details=true', (string) $requests[7]->getUri());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[TestWith([['notification' => ['title' => 'Hi']]])]
    #[TestWith([['data' => ['key' => 'value']]])]
    #[TestWith([[]])]
    public function testCustomMessageSnapshotsRecipientAndEmptyObjectsAcrossValidateAndRetry(array $fields): void
    {
        $makeMessage = static fn(): Message => new class($fields) implements Message {
            public int $calls = 0;

            /**
             * @param array<string, mixed> $fields
             */
            public function __construct(private readonly array $fields)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                ++$this->calls;

                return ['token' => 'token'.$this->calls, 'android' => (object) [], ...$this->fields];
            }
        };

        // Direct send serializes once and keeps the reported target
        $direct = $makeMessage();
        $mock = new MockHandler([new Response(200, [], '{"name":"sent"}')]);
        $directReport = $this->messagingWithResponses($mock)->sendAll([$direct])->getItems()[0];
        $this->assertSame(1, $direct->calls);
        $this->assertSame('token1', $directReport->target()->value());
        $this->assertStringContainsString('"android":{}', (string) $mock->getLastRequest()?->getBody());

        // Validation and failure retry both replay the frozen snapshot without re-calling jsonSerialize()
        foreach ([true, false] as $validateOnly) {
            $message = $makeMessage();
            $replayMock = new MockHandler([
                $validateOnly
                    ? new Response(200, [], '{}')
                    : new ConnectException('offline', new Request('POST', '/messages:send')),
                new Response(200, [], '{"name":"replayed"}'),
            ]);
            $messaging = $this->messagingWithResponses($replayMock);
            $item = $messaging->sendAll([$message], $validateOnly)->getItems()[0];
            $firstRequest = Json::decode((string) $replayMock->getLastRequest()?->getBody(), false);
            $this->assertInstanceOf(stdClass::class, $firstRequest);
            $this->assertSame('token1', $item->target()->value());

            $replay = $item->message();
            $this->assertInstanceOf(Message::class, $replay);
            $messaging->send($replay);
            $this->assertSame(Json::encode(['message' => $firstRequest->message]), (string) $replayMock->getLastRequest()?->getBody());
            $this->assertSame(1, $message->calls);
        }
    }

    public function testObjectCustomMessagePreservesEmptyJsonObjectsAndReusesSnapshot(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(200, [], '{"name":"retried"}'),
            new Response(200, [], '{"name":"sent-1"}'),
            new Response(200, [], '{"name":"sent-2"}'),
        ], $requests);

        $emptyMessage = new class implements Message {
            public function jsonSerialize(): stdClass
            {
                return new stdClass();
            }
        };
        $retry = $messaging->sendAll([$emptyMessage])->failures()->getItems()[0]->message();
        $this->assertSame('{"message":{}}', (string) $requests[0]->getBody());
        $this->assertInstanceOf(Message::class, $retry);
        $messaging->sendAll([$retry]);
        $this->assertSame('{"message":{}}', (string) $requests[1]->getBody());

        $dataListMessage = new class implements Message {
            public function jsonSerialize(): stdClass
            {
                return (object) ['token' => 'tok-1', 'data' => []];
            }
        };
        $first = $messaging->sendAll([$dataListMessage], true);
        $this->assertStringContainsString('"data":{}', (string) $requests[2]->getBody());
        $replay = $first->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $replay);
        $second = $messaging->sendAll([$replay], true);
        $this->assertSame($replay, $second->getItems()[0]->message());
    }

    #[TestWith([true, true, false])]
    #[TestWith([true, false, false])]
    #[TestWith([false, false, false])]
    #[TestWith([true, true, true])]
    #[TestWith([false, false, true])]
    public function testReplayingARawMessageKeepsTheOriginalRecipient(bool $success, bool $validateOnly, bool $wrap): void
    {
        $mock = new MockHandler([
            $success ? new Response(200, [], '{}') : new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(200, [], '{}'),
        ]);
        $messaging = $this->messagingWithResponses($mock);
        $token = 'first';
        $payload = ['token' => &$token];
        $input = $wrap ? new RawMessageFromArray($payload) : $payload;
        $report = $messaging->sendAll([$input], $validateOnly)->getItems()[0];
        $token = 'second';

        $this->assertSame($success, $report->isSuccess());
        $this->assertNotSame($token, $report->target()->value());
        $message = $report->message();
        $this->assertInstanceOf(Message::class, $message);
        $messaging->send($message);
        $this->assertSame('{"message":{"token":"first"}}', (string) $mock->getLastRequest()?->getBody());
    }

    public function testRetryingAFailedMulticastMessagePreservesTheRequestBody(): void
    {
        $message = new class implements Message {
            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    'data' => ['key' => 'value'],
                    'android' => (object) [],
                    'apns' => ['payload' => ['custom' => (object) ['0' => 'zero']]],
                ];
            }
        };
        $mock = new MockHandler([
            new Response(200, [], '{"name":"sent"}'),
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(200, [], '{"name":"retried"}'),
        ]);
        $messaging = $this->messagingWithResponses($mock);
        $report = $messaging->sendMulticast($message, ['first', 'second']);
        $body = (string) $mock->getLastRequest()?->getBody();
        $this->assertStringContainsString('"token":"second"', $body);
        $this->assertStringContainsString('"android":{}', $body);
        $this->assertStringContainsString('"custom":{"0":"zero"}', $body);

        $first = $report->successes()->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $first);
        $copy = $first->jsonSerialize();
        $this->assertSame('value', $copy['data']['key']);
        $this->assertInstanceOf(stdClass::class, $copy['android']);
        $copy['android']->priority = 'high';

        $retry = $report->failures()->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $retry);
        $messaging->send($retry);
        $this->assertSame($body, (string) $mock->getLastRequest()?->getBody());
        $this->assertEquals(new stdClass(), $first->jsonSerialize()['android']);
    }

    public function testInvalidApsStopsTheWholeBatchBeforeSending(): void
    {
        foreach ([
            ['apns' => ['payload' => ['aps' => 'broken']], 'expected' => 'apns.payload.aps'],
            ['apns' => 'broken', 'expected' => 'apns field'],
        ] as $case) {
            $apns = $case['apns'];
            $message = new readonly class($apns) implements Message {
                public function __construct(private mixed $apns)
                {
                }

                /**
                 * @return array<string, mixed>
                 */
                public function jsonSerialize(): array
                {
                    return ['token' => 'second', 'data' => ['key' => 'value'], 'apns' => $this->apns];
                }
            };
            $mock = new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]);

            try {
                $this->messagingWithResponses($mock)->sendAll([['token' => 'first'], $message]);
                $this->fail('Expected invalid apns to stop the whole batch.');
            } catch (InvalidArgument $e) {
                $this->assertStringContainsString($case['expected'], $e->getMessage());
                $this->assertNull($mock->getLastRequest());
            }
        }
    }

    public function testTokenValidationSkipsInconclusiveResultsAndRetainsThemInReport(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{}'),
            new Response(404, [], '{"error":{"message":"Requested entity was not found."}}'),
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(400, [], '{"error":{"message":"The registration token is not a valid FCM registration token"}}'),
            new Response(200, [], '[]'),
            new Response(200, [], '[1]'),
            new Response(200, [], '{}'),
            new ConnectException('offline', new Request('POST', '/messages:send')),
        ]);
        $messaging = $this->messagingWithResponses($mock);

        $result = $messaging->validateRegistrationTokens(['first', 'second', 'third', 'fourth', 'list-empty', 'list-int']);
        $this->assertSame(['valid' => ['first'], 'unknown' => ['second'], 'invalid' => ['fourth']], $result);
        $this->assertTrue(Json::decode((string) $mock->getLastRequest()?->getBody(), true)['validate_only']);

        $report = $messaging->sendMulticast([], ['ok', 'err'], validateOnly: true);
        $this->assertSame(['ok'], $report->validTokens());
        $this->assertSame([], $report->invalidTokens());
        $this->assertSame([], $report->unknownTokens());
        $failure = $report->failures()->getItems()[0];
        $this->assertSame('err', $failure->target()->value());
        $this->assertInstanceOf(ApiConnectionFailed::class, $failure->error());
    }

    public function testTopicAndUnsubscribeOperationsIsolateFailuresAndSortResults(): void
    {
        $multiTopicLookup = new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"},"alpha":{"addDate":"2026-01-01"}}}}');
        $newsLookup = new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}');
        $netLookup = new Response(200, [], '{"rel":{"topics":{"net-topic":{"addDate":"2026-01-01"}}}}');
        $forbiddenLookup = new Response(200, [], '{"rel":{"topics":{"forbidden-topic":{"addDate":"2026-01-01"}}}}');
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            // unsubscribeFromAllTopics: failed lookup + batched removal for shared topic (ok + INTERNAL) + separate topic failures (ConnectException, 403 "OK")
            new ConnectException('offline', new Request('GET', '/iid/t-fail')),
            $multiTopicLookup,
            $newsLookup,
            $netLookup,
            $forbiddenLookup,
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"results":[{},{"error":"INTERNAL"}]}'),
            new ConnectException('net-down', new Request('POST', '/iid/v1:batchRemove')),
            new Response(403, [], '{"error":{"message":"OK"}}'),
            // subscribeToTopics: sorted keys + mixed HTTP 403 / empty object / partial null result
            new Response(403, [], '{"error":"Forbidden"}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{"results":[null,{}]}'),
        ], $requests);

        $unsubscribed = $messaging->unsubscribeFromAllTopics(['t-2-fail', 't-1-ok', 't-3-err', 't-4-net', 't-5-403-ok']);
        $this->assertSame(['t-1-ok', 't-2-fail', 't-3-err', 't-4-net', 't-5-403-ok'], array_keys($unsubscribed));
        $this->assertSame(['alpha', 'news'], $unsubscribed['t-1-ok']);
        $this->assertIsString($unsubscribed['t-2-fail']);
        $this->assertStringContainsString('offline', $unsubscribed['t-2-fail']);
        $this->assertSame('news: INTERNAL', $unsubscribed['t-3-err']);
        $this->assertSame('net-topic: net-down', $unsubscribed['t-4-net']);
        $this->assertSame('forbidden-topic: OK', $unsubscribed['t-5-403-ok']);
        // Shared topic "news" is batched into a single batchRemove request containing both subscribed tokens.
        $this->assertSame(
            ['to' => '/topics/news', 'registration_tokens' => ['t-1-ok', 't-3-err']],
            Json::decode((string) $requests[6]->getBody(), true),
        );

        $subscribed = $messaging->subscribeToTopics(['zeta', 'alpha', 'middle'], ['t1', 't2']);
        $this->assertSame(['alpha', 'middle', 'zeta'], array_keys($subscribed));
        $this->assertIsString($subscribed['zeta']);
        $this->assertIsString($subscribed['alpha']);
        $this->assertSame(['t1' => 'UNKNOWN', 't2' => 'OK'], $subscribed['middle']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testSubscriptionsAreRemovedBeforeLookingUpTheNextBatch(bool $repeatFirstToken): void
    {
        $tokens = ['first'];
        $responses = [new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}')];
        for ($i = 1; $i < AppInstanceApiClient::MAX_CONCURRENT_REQUESTS; ++$i) {
            $tokens[] = 'token'.$i;
            $responses[] = new Response(200, [], '{}');
        }

        if ($repeatFirstToken) {
            $tokens[] = RegistrationToken::fromValue('first');
        }

        $tokens[] = 'last';
        $responses[] = new Response(200, [], '{"results":[{}]}');
        $responses[] = new Response(200, [], '{}');

        $mock = new MockHandler($responses);
        $result = $this->messagingWithResponses($mock)->unsubscribeFromAllTopics($tokens);

        $this->assertCount(AppInstanceApiClient::MAX_CONCURRENT_REQUESTS + 1, $result);
        $this->assertSame(['news'], $result['first']);
        $this->assertSame([], $result['last']);
        $this->assertSame('/iid/last', $mock->getLastRequest()?->getUri()->getPath());
    }

    public function testUnsubscribeFromAllTopicsContinuesAfterBatchWithNoSubscriptions(): void
    {
        $tokens = [];
        $responses = [];
        for ($i = 0; $i < AppInstanceApiClient::MAX_CONCURRENT_REQUESTS; ++$i) {
            $tokens[] = 'empty'.$i;
            $responses[] = new Response(200, [], '{}');
        }

        $tokens[] = 'subscribed';
        $responses[] = new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}');
        $responses[] = new Response(200, [], '{"results":[{}]}');

        $result = $this->messagingWithResponses(new MockHandler($responses))->unsubscribeFromAllTopics($tokens);

        $this->assertCount(AppInstanceApiClient::MAX_CONCURRENT_REQUESTS + 1, $result);
        $this->assertSame(['news'], $result['subscribed']);
    }

    public function testUnsubscribeFromAllTopicsRedactsTokensInSharedRemovalError(): void
    {
        $lookup = new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}');
        $messaging = $this->messagingWithResponses(new MockHandler([
            $lookup,
            $lookup,
            new Response(400, [], '{"error":"Rejected token tok1:two and tok1%3atwo"}'),
            $lookup,
            $lookup,
            new Response(200, [], '{"results":[{"error":"Rejected tok1:two, tok1%3Atwo and tok1%3atwo"},{}]}'),
        ]));

        $topicFailure = $messaging->unsubscribeFromAllTopics(['tok1', 'tok1:two']);

        $this->assertSame('news: Rejected token [REDACTED] and [REDACTED]', $topicFailure['tok1']);
        $this->assertSame('news: Rejected token [REDACTED] and [REDACTED]', $topicFailure['tok1:two']);

        $perTokenFailure = $messaging->unsubscribeFromAllTopics(['tok1', 'tok1:two']);

        $this->assertSame('news: Rejected [REDACTED], [REDACTED] and [REDACTED]', $perTokenFailure['tok1']);
        $this->assertSame(['news'], $perTokenFailure['tok1:two']);
    }

    public function testRelativeRetryAfterDeadlineUsesResponseReceiptTime(): void
    {
        $clock = FrozenClock::at(new DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $converter = new MessagingApiExceptionConverter($clock);
        $index = 0;

        $handler = static function () use (&$index, $clock): PromiseInterface {
            $current = $index++;

            if ($current === 0) {
                return Create::promiseFor(new Response(429, ['Retry-After' => '60'], '{"error":{"message":"Quota exceeded"}}'));
            }

            if ($current === 25) {
                $clock->setTo(new DateTimeImmutable('2026-01-01T00:02:00+00:00'));
            }

            return Create::promiseFor(new Response(200, [], '{"name":"projects/p/messages/'.$current.'"}'));
        };

        $client = new Client(['handler' => $handler]);
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $messages = [];
        for ($i = 0; $i < 26; ++$i) {
            $messages[] = CloudMessage::new()->withToken('tok-'.$i);
        }

        $report = $messaging->sendAll($messages);
        $firstError = $report->getItems()[0]->error();

        $this->assertInstanceOf(QuotaExceeded::class, $firstError);
        $this->assertEquals(new DateTimeImmutable('2026-01-01T00:01:00+00:00'), $firstError->retryAfter());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCustomMessageKeepsEmptyObjectsWhenAddingApnsDefaults(bool $alert): void
    {
        $message = new readonly class($alert) implements Message {
            public function __construct(private bool $alert)
            {
            }

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    'token' => 'first',
                    'android' => (object) [],
                    'apns' => ['payload' => ['custom' => (object) []]],
                    ...($this->alert ? ['notification' => ['title' => 'Hi']] : ['data' => ['key' => 'value']]),
                ];
            }
        };

        $mock = new MockHandler([new Response(200, [], '{"name":"sent"}')]);
        $this->messagingWithResponses($mock)->send($message);

        $body = (string) $mock->getLastRequest()?->getBody();
        $this->assertStringContainsString('"android":{}', $body);
        $this->assertStringContainsString('"custom":{}', $body);
        $apns = Json::decode($body, true)['message']['apns'];
        $this->assertSame($alert ? 'alert' : 'background', $apns['headers']['apns-push-type']);
        $this->assertSame($alert ? null : 1, $apns['payload']['aps']['content-available'] ?? null);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTopicChangesDeduplicateNormalizedAliasesAndBoundInFlightRequests(bool $subscribe): void
    {
        $limit = AppInstanceApiClient::MAX_CONCURRENT_REQUESTS;
        $topics = [
            ...array_fill(0, ($limit * 2) + 1, 'news'),
            '/topic/news',
            '/topics/news',
            '/topic/alerts',
            '/topics/alerts',
        ];
        for ($i = 0; $i < $limit; ++$i) {
            $topics[] = 'topic'.$i;
        }

        $state = new class {
            public int $started = 0;

            public int $inFlight = 0;

            public int $peakInFlight = 0;
        };

        $handler = static function () use ($state): PromiseInterface {
            ++$state->started;
            ++$state->inFlight;
            $state->peakInFlight = max($state->peakInFlight, $state->inFlight);

            $promise = new Promise(static function () use (&$promise, $state): void {
                --$state->inFlight;
                if ($promise instanceof Promise) {
                    $promise->resolve(new Response(200, [], '{"results":[{}]}'));
                }
            });

            return $promise;
        };

        $messaging = $this->messagingWithHandler($handler);
        $result = $subscribe
            ? $messaging->subscribeToTopics($topics, 'token')
            : $messaging->unsubscribeFromTopics($topics, 'token');

        $expectedCount = $limit + 2;
        $this->assertSame($expectedCount, $state->started);
        $this->assertSame($limit, $state->peakInFlight);
        $this->assertSame(0, $state->inFlight);
        $this->assertCount($expectedCount, $result);
        $this->assertSame(['token' => 'OK'], $result['news']);
        $this->assertSame(['token' => 'OK'], $result['alerts']);
    }

    #[TestWith([true, false, 200, '<html>bad gateway</html>', MessagingError::class])]
    #[TestWith([false, false, 200, '<html>bad gateway</html>', MessagingError::class])]
    #[TestWith([true, true, 200, '<html>bad gateway</html>', MessagingError::class])]
    #[TestWith([true, false, 200, 'null', MessagingError::class])]
    #[TestWith([true, false, 400, 'null', InvalidMessage::class])]
    public function testBatchSendIsolatesMalformedAndScalarResponses(
        bool $malformedSecond,
        bool $multicast,
        int $status,
        string $malformedBody,
        string $expectedError,
    ): void {
        $responses = $malformedSecond
            ? [new Response(200, [], '{"name":"sent"}'), new Response($status, [], $malformedBody)]
            : [new Response($status, [], $malformedBody), new Response(200, [], '{"name":"sent"}')];

        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging($responses, $requests);

        $report = $multicast
            ? $messaging->sendMulticast(CloudMessage::new(), ['tok-1', 'tok-2'])
            : $messaging->sendAll([
                CloudMessage::new()->withToken('tok-1'),
                CloudMessage::new()->withToken('tok-2'),
            ]);

        $this->assertCount(2, $requests);
        $this->assertCount(1, $report->successes());
        $this->assertCount(1, $report->failures());

        $items = $report->getItems();
        $successItem = $malformedSecond ? $items[0] : $items[1];
        $failureItem = $malformedSecond ? $items[1] : $items[0];

        $this->assertSame(['name' => 'sent'], $successItem->result());
        $this->assertInstanceOf($expectedError, $failureItem->error());
        $this->assertFalse($failureItem->messageTargetWasInvalid());
        $this->assertFalse($failureItem->messageWasSentToUnknownToken());
    }

    public function testSingleSendConvertsMalformedSuccessAndScalarErrorResponses(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '<html>bad gateway</html>'),
            new Response(200, [], 'null'),
            new Response(400, [], '"bad request"'),
        ]));

        foreach ([MessagingError::class, MessagingError::class, InvalidMessage::class] as $expectedClass) {
            try {
                $messaging->send(CloudMessage::new()->withToken('tok-1'));
                $this->fail('Expected '.$expectedClass);
            } catch (Throwable $e) {
                $this->assertInstanceOf($expectedClass, $e);
                if ($e instanceof InvalidMessage) {
                    $this->assertSame([], $e->errors());
                }
            }
        }
    }

    public function testNumericTopicsAreSupportedInLookupAndRemoval(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"rel":{"topics":{"123":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"rel":{}}'),
            new Response(200, [], '{"rel":{"topics":{"0":{}}}}'),
            new Response(200, [], '{"results":[{}]}'),
        ], $requests);

        $instance = $messaging->getAppInstance('token-1');
        $this->assertTrue($instance->isSubscribedToTopic('123'));

        $emptyRelInstance = $messaging->getAppInstance('token-1');
        $this->assertCount(0, $emptyRelInstance->topicSubscriptions());

        $this->assertSame('{"12345":["0"]}', Json::encode($messaging->unsubscribeFromAllTopics('12345')));
        $this->assertSame(
            ['to' => '/topics/0', 'registration_tokens' => ['12345']],
            Json::decode((string) $requests[3]->getBody(), true),
        );
    }

    public function testAppInstanceRejectsMalformedPayloadsAndPreservesServerErrors(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"rel":{"topics":["news"]}}'),
            new Response(200, [], '{"rel":{"topics":{"bad name":{}}}}'),
            new Response(200, [], '{"rel":{"topics":"news"}}'),
            new Response(200, [], 'null'),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"not-a-date"}}}}'),
            new Response(200, [], '{"rel":{"topics":{"bad name":{}}}}'),
            new Response(503, [], '{"error":"unavailable"}'),
            new Response(400, [], '{"error":"InvalidToken"}'),
        ], $requests);

        // Malformed topic maps in unsubscribeFromAllTopics must not dispatch removal requests
        $listTopicsResult = $messaging->unsubscribeFromAllTopics('token-1');
        $this->assertIsString($listTopicsResult['token-1']);
        $badTopicResult = $messaging->unsubscribeFromAllTopics('token-1');
        $this->assertIsString($badTopicResult['token-1']);
        $this->assertCount(2, $requests);

        foreach ([
            MessagingError::class,
            MessagingError::class,
            MessagingError::class,
            MessagingError::class,
            ServerUnavailable::class,
            InvalidArgument::class,
        ] as $expectedClass) {
            try {
                $messaging->getAppInstance('token-1');
                $this->fail('Expected '.$expectedClass);
            } catch (Throwable $e) {
                $this->assertInstanceOf($expectedClass, $e);
            }
        }
    }

    public function testTopicBatchHandlesMalformedSuccessPayloads(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '{}'),
            new Response(200, [], '{"results":null}'),
            new Response(200, [], '{"results":[{},{}]}'),
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"results":[[]]}'),
            new Response(200, [], '{"results":[{"error":false}]}'),
            new Response(200, [], '{"results":[{"error":"OK"}]}'),
            new Response(200, [], '{"results":[{"error":[]}]}'),
            new Response(200, [], 'null'),
        ]));

        $this->assertSame(['news' => 'Invalid response from Instance ID API'], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => 'Invalid response from Instance ID API'], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => ['t1' => 'OK']], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => ['t1' => 'OK', 't2' => 'UNKNOWN']], $messaging->subscribeToTopic('news', ['t1', 't2']));
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $messaging->subscribeToTopic('news', 't1'));
        $this->assertSame(['news' => 'Invalid response from Instance ID API'], $messaging->subscribeToTopic('news', 't1'));
    }

    public function testSendWithNumericDataKeyAndCustomMulticastNormalizesDataMaps(): void
    {
        $customMessage = new class implements Message {
            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return [
                    'android' => ['data' => ['0' => 'y']],
                    'webpush' => ['data' => []],
                ];
            }
        };

        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"sent"}'),
            new Response(200, [], '{"name":"sent"}'),
            new Response(200, [], '{"name":"sent"}'),
            new Response(200, [], '{"name":"validated"}'),
            new Response(200, [], '{"name":"sent"}'),
        ], $requests);

        $messaging->send(['token' => 't1', 'data' => ['0' => 'zero', '123' => 'num']]);
        $messaging->send(CloudMessage::new()->withToken('t1')->withData(['0' => 'zero']));
        $messaging->send([
            'token' => 't1',
            'android' => ['data' => ['0' => 'a']],
            'webpush' => ['data' => ['0' => 'w']],
        ]);

        $this->assertStringContainsString('"data":{"0":"zero","123":"num"}', (string) $requests[0]->getBody());
        $this->assertStringContainsString('"data":{"0":"zero"}', (string) $requests[1]->getBody());
        $this->assertStringContainsString('"android":{"data":{"0":"a"}}', (string) $requests[2]->getBody());
        $this->assertStringContainsString('"webpush":{"data":{"0":"w"}}', (string) $requests[2]->getBody());

        $report = $messaging->sendMulticast($customMessage, ['tok-1'], validateOnly: true);
        $replay = $report->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $replay);
        $messaging->send($replay);

        foreach ([$requests[3], $requests[4]] as $request) {
            $body = (string) $request->getBody();
            $this->assertStringContainsString('"android":{"data":{"0":"y"}}', $body);
            $this->assertStringContainsString('"webpush":{"data":{}}', $body);
        }
    }

    public function testClientWithHttpErrorsDisabledStillReportsHttpFailures(): void
    {
        $messaging = $this->messagingWithResponses(
            new MockHandler([
                new Response(403, [], '{"error":{"message":"Denied"}}'),
                new Response(401, [], '{"error":{"message":"Unauthenticated"}}'),
                new Response(400, [], '{"error":{"message":"INVALID_ARGUMENT"}}'),
                new Response(400, [], '{"error":"Bad Request"}'),
                new Response(400, [], '{"error":"Bad Request"}'),
            ]),
            clientOptions: ['http_errors' => false],
        );

        $this->assertSame(
            ['valid' => [], 'unknown' => [], 'invalid' => []],
            $messaging->validateRegistrationTokens(['tok-1', 'tok-2']),
        );

        $report = $messaging->sendAll([CloudMessage::new()->withToken('tok-1')]);
        $this->assertCount(1, $report->failures());
        $this->assertInstanceOf(InvalidMessage::class, $report->getItems()[0]->error());

        $this->assertIsString($messaging->subscribeToTopic('news', 'tok-1')['news']);

        $this->expectException(InvalidArgument::class);
        $messaging->getAppInstance('tok-1');
    }

    public function testValidatedCloudMessageFreezesNestedMutableObjectsBeforeReplay(): void
    {
        $nested = (object) ['account' => 'first'];
        $message = CloudMessage::fromArray([
            'token' => 'tok-1',
            'webpush' => [
                'notification' => [
                    'title' => 'Hi',
                    'data' => $nested,
                ],
            ],
        ]);

        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"validated"}'),
            new Response(200, [], '{"name":"sent"}'),
        ], $requests);

        $report = $messaging->sendAll([$message], validateOnly: true)->getItems()[0];
        $nested->account = 'second';

        $replay = $report->message();
        $this->assertInstanceOf(Message::class, $replay);
        $messaging->send($replay);

        $this->assertCount(2, $requests);
        $this->assertSame('first', Json::decode((string) $requests[1]->getBody(), true)['message']['webpush']['notification']['data']['account'] ?? null);
    }

    public function testSendAllRejectsScalarCustomMessageBeforeDispatchingAnyRequests(): void
    {
        foreach ([null, 'bad', 123, true] as $scalar) {
            /** @var list<RequestInterface> $requests */
            $requests = [];
            $messaging = $this->recordingMessaging([], $requests);
            $malformed = new readonly class($scalar) implements Message {
                public function __construct(private mixed $value)
                {
                }

                public function jsonSerialize(): mixed
                {
                    return $this->value;
                }
            };

            try {
                $messaging->sendAll([CloudMessage::new()->withToken('tok-1'), $malformed]);
                $this->fail('Expected InvalidArgument for scalar custom message.');
            } catch (InvalidArgument) {
                $this->assertSame([], $requests);
            }
        }
    }

    public function testSendAllRedactsTokensAndPayloadsFromFailureTraces(): void
    {
        $firstToken = 'secret-first-recipient-token';
        $firstSecret = 'secret-first-recipient-payload';
        $secondToken = 'secret-second-recipient-token';
        $secondSecret = 'secret-second-recipient-payload';

        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(400, [], '{"error":{"message":"INVALID_ARGUMENT"}}'),
            new Response(200, [], '{"name":"projects/p/messages/2"}'),
            static function (RequestInterface $request): never {
                throw new ConnectException('network down', $request);
            },
        ]));

        $this->withExceptionArgs(function () use ($messaging, $firstToken, $firstSecret, $secondToken, $secondSecret): void {
            $report = $messaging->sendAll([
                CloudMessage::new()->withToken($firstToken)->withData(['secret' => $firstSecret]),
                CloudMessage::new()->withToken($secondToken)->withData(['secret' => $secondSecret]),
            ]);
            $error = $report->getItems()[1]->error();
            $this->assertInstanceOf(InvalidMessage::class, $error);
            $this->assertNull($error->getPrevious());
            $this->assertTraceRedacts($error, $firstToken, $firstSecret, $secondToken, $secondSecret);

            $transportReport = $messaging->sendAll([
                CloudMessage::new()->withToken($firstToken)->withData(['secret' => $firstSecret]),
                CloudMessage::new()->withToken($secondToken)->withData(['secret' => $secondSecret]),
            ]);
            $transportError = $transportReport->getItems()[1]->error();
            $this->assertInstanceOf(ApiConnectionFailed::class, $transportError);
            $this->assertNull($transportError->getPrevious());
            $this->assertTraceRedacts($transportError, $firstToken, $firstSecret, $secondToken, $secondSecret);

            try {
                $messaging->sendAll([[
                    'condition' => "'a' in topics && 'b",
                    'data' => ['secret' => $firstSecret],
                ]]);
                $this->fail('Expected InvalidArgument for malformed condition.');
            } catch (InvalidArgument $e) {
                $this->assertTraceRedacts($e, $firstSecret);
            }
        });
    }

    public function testGetAppInstanceRedactsRegistrationTokenInExceptionTraces(): void
    {
        $tokenSentinel = 'secret-app-instance-token-sentinel';
        $payloadSentinel = 'secret-message-payload-sentinel';
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(503, [], '{"error":{"message":"Unavailable"}}'),
            new Response(200, [], '{malformed'),
            new Response(200, [], '{"rel":{"topics":{"bad name":{}}}}'),
            static function (RequestInterface $request): never {
                throw new ConnectException('cURL error 6 for '.$request->getUri(), $request);
            },
        ]));

        $this->withExceptionArgs(function () use ($messaging, $tokenSentinel, $payloadSentinel): void {
            foreach ([0, 1, 2, 3] as $attempt) {
                try {
                    $messaging->getAppInstance($tokenSentinel);
                    $this->fail('Expected MessagingException on attempt #'.$attempt);
                } catch (MessagingException $e) {
                    $this->assertNull($e->getPrevious());
                    $this->assertTraceRedacts($e, $tokenSentinel);
                }
            }

            $badUtf8 = "\xB1\x31";
            foreach ([
                CloudMessage::new()->withToken($tokenSentinel)->withData(['secret' => $payloadSentinel])->withNotification(['title' => $badUtf8]),
                new RawMessageFromArray(['token' => $tokenSentinel, 'data' => ['secret' => $payloadSentinel], 'notification' => ['title' => $badUtf8]]),
            ] as $index => $message) {
                try {
                    $messaging->send($message);
                    $this->fail('Expected UnexpectedValueException on built-in serializer #'.$index);
                } catch (UnexpectedValueException $e) {
                    $this->assertNull($e->getPrevious());
                    $this->assertTraceRedacts($e, $tokenSentinel, $payloadSentinel);
                }
            }

            // Pending async promise rejecting with ConnectException must not expose the registration token in traces
            $pending = new Promise();
            $asyncApi = new AppInstanceApiClient(
                new Client(['handler' => static fn(): PromiseInterface => $pending]),
                new MessagingApiExceptionConverter(),
            );
            $resultPromise = $asyncApi->getAppInstanceAsync(RegistrationToken::fromValue($tokenSentinel));
            $request = new Request('GET', 'https://iid.googleapis.com/iid/'.$tokenSentinel.'?details=true');
            $pending->reject(new ConnectException('cURL error 6 for '.$request->getUri(), $request));

            $caught = null;
            try {
                $resultPromise->wait();
            } catch (Throwable $e) {
                $caught = $e;
            }

            $this->assertInstanceOf(ApiConnectionFailed::class, $caught);
            $this->assertNull($caught->getPrevious());
            $this->assertTraceRedacts($caught, $tokenSentinel);

            // Cancelling a pending lookup must not throw LogicException when draining the promise queue
            $cancellablePending = new Promise();
            $cancelApi = new AppInstanceApiClient(
                new Client(['handler' => static fn(): PromiseInterface => $cancellablePending]),
                new MessagingApiExceptionConverter(),
            );
            $cancelPromise = $cancelApi->getAppInstanceAsync(RegistrationToken::fromValue($tokenSentinel));
            $cancelPromise->cancel();
            PromiseUtils::queue()->run();
            $this->assertSame(PromiseInterface::REJECTED, $cancelPromise->getState());

            // Existing MessagingException metadata (errors, retryAfter) must be preserved on rejection
            $retryAt = new DateTimeImmutable('2026-12-19T00:00:00Z');
            $quota = (new QuotaExceeded('quota'))
                ->withErrors(['error' => ['status' => 'RESOURCE_EXHAUSTED']])
                ->withRetryAfter($retryAt);
            $metaPending = new Promise();
            $metaApi = new AppInstanceApiClient(
                new Client(['handler' => static fn(): PromiseInterface => $metaPending]),
                new MessagingApiExceptionConverter(),
            );
            $metaPromise = $metaApi->getAppInstanceAsync(RegistrationToken::fromValue($tokenSentinel));
            $metaPending->reject($quota);

            $caughtQuota = null;
            try {
                $metaPromise->wait();
            } catch (Throwable $e) {
                $caughtQuota = $e;
            }

            $this->assertSame($quota, $caughtQuota);
            $this->assertSame(['error' => ['status' => 'RESOURCE_EXHAUSTED']], $caughtQuota->errors());
            $this->assertSame($retryAt, $caughtQuota->retryAfter());
        });
    }

    public function testRedirectLimitFailureDoesNotAbortMixedTopicUnsubscribeOrSendBatch(): void
    {
        $redirectToken = 'tok:redirect:secret';
        $sendRedirectToken = 'tok-send-redirect-secret';
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            static function (RequestInterface $request) use ($redirectToken): never {
                throw new TooManyRedirectsException(
                    'Will not follow more than 5 redirects for '.$request->getUri().' ('.$redirectToken.')',
                    $request,
                    new Response(302),
                );
            },
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            static function (RequestInterface $request) use ($sendRedirectToken): never {
                throw RequestException::create(
                    $request,
                    new Response(302, [], 'Redirecting for token '.$sendRedirectToken, '1.1', 'Found for '.$sendRedirectToken),
                );
            },
        ], $requests);

        $unsubscribed = $messaging->unsubscribeFromAllTopics(['tok-1', $redirectToken]);

        $this->assertSame(['news'], $unsubscribed['tok-1']);
        $this->assertIsString($unsubscribed[$redirectToken]);
        $this->assertStringContainsString('Will not follow more than 5 redirects', $unsubscribed[$redirectToken]);
        $this->assertStringNotContainsString($redirectToken, $unsubscribed[$redirectToken]);
        $this->assertStringNotContainsString(rawurlencode($redirectToken), $unsubscribed[$redirectToken]);
        $this->assertCount(3, $requests);

        $sendReport = $messaging->sendAll([
            CloudMessage::new()->withToken('tok-1'),
            CloudMessage::new()->withToken($sendRedirectToken),
        ]);

        $this->assertCount(1, $sendReport->successes());
        $this->assertCount(1, $sendReport->failures());
        $sendError = $sendReport->getItems()[1]->error();
        $this->assertInstanceOf(MessagingError::class, $sendError);
        $this->assertSame('Unexpected HTTP 302 response from the API.', $sendError->getMessage());
        $this->assertStringNotContainsString($sendRedirectToken, $sendError->getMessage());
    }

    public function testCustomMessageWithNulPrefixedKeyDispatchesAndRedactsFailureTraces(): void
    {
        $tokenSentinel = 'secret-nul-key-token';
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(200, [], '{"name":"projects/p/messages/2"}'),
        ], $requests);

        $customMessage = new class($tokenSentinel) implements Message {
            /**
             * @var array<string, mixed>
             */
            public array $payload;

            public function __construct(string $token)
            {
                $this->payload = [
                    'token' => $token,
                    'android' => ['data' => ["\0k" => 'v']],
                ];
            }

            /**
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return $this->payload;
            }
        };

        $report = $messaging->sendAll([$customMessage], validateOnly: true);
        $customMessage->payload['android']['data']["\0k"] = 'mutated';

        $expectedBody = '{"message":{"token":"'.$tokenSentinel.'","android":{"data":{"\u0000k":"v"}}},"validate_only":true}';
        $this->assertCount(1, $report->successes());
        $this->assertSame($expectedBody, (string) $requests[0]->getBody());

        $replay = $report->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $replay);
        $this->assertSame('{"token":"'.$tokenSentinel.'","android":{"data":{"\u0000k":"v"}}}', Json::encode($replay));

        $replayedReport = $messaging->sendAll([$replay], validateOnly: true);
        $this->assertCount(1, $replayedReport->successes());
        $this->assertSame($expectedBody, (string) $requests[1]->getBody());

        $this->withExceptionArgs(function () use ($messaging, $tokenSentinel): void {
            try {
                Util::decodeJson('{"token":"'.$tokenSentinel.'","android":{"data":{"\u0000k":"v"}}}', false);
                $this->fail('Expected UnexpectedValueException when decoding NUL-prefixed object key.');
            } catch (UnexpectedValueException $e) {
                $this->assertNull($e->getPrevious());
                $this->assertTraceRedacts($e, $tokenSentinel);
            }

            $badCustomMessage = new readonly class($tokenSentinel) implements Message {
                public function __construct(private string $token)
                {
                }

                /**
                 * @return array<string, mixed>
                 */
                public function jsonSerialize(): array
                {
                    return [
                        'token' => $this->token,
                        'android' => ['data' => ["\0k" => "\xB1\x31"]],
                    ];
                }
            };

            try {
                $messaging->send($badCustomMessage);
                $this->fail('Expected UnexpectedValueException for invalid UTF-8 in custom message.');
            } catch (UnexpectedValueException $e) {
                $this->assertNull($e->getPrevious());
                $this->assertTraceRedacts($e, $tokenSentinel);
            }

            try {
                $messaging->subscribeToTopics(['news'], [$tokenSentinel, "\xFF"]);
                $this->fail('Expected UnexpectedValueException for invalid UTF-8 subscription token.');
            } catch (UnexpectedValueException $e) {
                $this->assertNull($e->getPrevious());
                $this->assertTraceRedacts($e, $tokenSentinel);
            }
        });
    }

    public function testEmptyBodyHttp429ReturnsStatusFallbackForTopicSubscriptions(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(429, [], ''),
            new Response(429, [], ''),
        ]));

        $this->assertSame(['news' => 'HTTP 429 Too Many Requests'], $messaging->subscribeToTopic('news', 'tok-1'));
        $this->assertSame(['news' => 'HTTP 429 Too Many Requests'], $messaging->unsubscribeFromTopic('news', 'tok-1'));
    }

    public function testUnreadableResponseStreamDoesNotAbortUnsubscribeOrSendBatch(): void
    {
        $unreadableStream = FnStream::decorate(Utils::streamFor(''), [
            '__toString' => static function (): never {
                throw new RuntimeException('Stream is detached');
            },
        ]);

        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(503, [], $unreadableStream),
            static function (RequestInterface $request) use ($unreadableStream): never {
                throw new ServerException('Server error', $request, new Response(503, [], $unreadableStream));
            },
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(200, [], $unreadableStream),
            new Response(503, [], $unreadableStream),
        ]));

        $result = $messaging->unsubscribeFromAllTopics(['tok-1', 'tok-detached', 'tok-rejected-detached']);

        $this->assertSame(['news'], $result['tok-1']);
        $this->assertSame('Stream is detached', $result['tok-detached']);
        $this->assertSame('Stream is detached', $result['tok-rejected-detached']);

        $report = $messaging->sendAll([
            CloudMessage::new()->withToken('tok-1'),
            CloudMessage::new()->withToken('tok-2'),
            CloudMessage::new()->withToken('tok-3'),
        ]);

        $this->assertCount(1, $report->successes());
        $this->assertCount(2, $report->failures());
        $this->assertInstanceOf(MessagingError::class, $report->getItems()[1]->error());
        $this->assertInstanceOf(MessagingError::class, $report->getItems()[2]->error());
    }

    public function testRedirectsAreNotFollowedAndAreRejectedAcrossMessagingOperations(): void
    {
        $redirect = new Response(307, ['Location' => 'https://evil.example/steal'], '{}');
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            $redirect,
            $redirect,
            $redirect,
            $redirect,
            $redirect,
        ], $requests);

        $this->assertSame(
            ['valid' => [], 'unknown' => [], 'invalid' => []],
            $messaging->validateRegistrationTokens('tok-1'),
        );

        $report = $messaging->sendAll([CloudMessage::new()->withToken('tok-1')]);
        $this->assertCount(0, $report->successes());
        $this->assertCount(1, $report->failures());
        $error = $report->getItems()[0]->error();
        $this->assertInstanceOf(MessagingError::class, $error);
        $this->assertSame('Unexpected HTTP 307 response from the API.', $error->getMessage());

        $this->assertSame(
            ['news' => 'Unexpected HTTP 307 response from the API.'],
            $messaging->subscribeToTopic('news', 'tok-1'),
        );

        $this->assertSame(
            ['tok-1' => 'Unexpected HTTP 307 response from the API.'],
            $messaging->unsubscribeFromAllTopics('tok-1'),
        );

        try {
            $messaging->getAppInstance('tok-1');
            $this->fail('Expected MessagingError on HTTP 307 redirect.');
        } catch (MessagingError $e) {
            $this->assertSame('Unexpected HTTP 307 response from the API.', $e->getMessage());
        }

        $this->assertCount(5, $requests);
        foreach ($requests as $request) {
            $this->assertNotSame('evil.example', $request->getUri()->getHost());
        }
    }

    public function testRequestFactoryNormalizesObjectDataWithoutMutatingCallerObject(): void
    {
        $android = (object) ['data' => []];
        $factory = new RequestFactory(new HttpFactory(), new HttpFactory());

        $request = $factory->createRequest(['token' => 'tok-1', 'android' => $android], 'project-id', false);

        $this->assertSame('{"message":{"token":"tok-1","android":{"data":{}}}}', (string) $request->getBody());
        $this->assertSame('{"data":[]}', Json::encode($android));
    }

    /**
     * @param list<Response|Throwable|callable> $responses
     * @param list<RequestInterface> $requests
     */
    private function recordingMessaging(array $responses, array &$requests): Messaging
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        return $this->messagingWithHandler($stack);
    }

    /**
     * @param array<string, mixed> $clientOptions
     */
    private function messagingWithResponses(
        MockHandler $mock,
        array $clientOptions = [],
        ?EventDispatcherInterface $dispatcher = null,
    ): Messaging {
        return $this->messagingWithHandler(HandlerStack::create($mock), $clientOptions, $dispatcher);
    }

    /**
     * @param array<string, mixed> $clientOptions
     */
    private function messagingWithHandler(
        callable $handler,
        array $clientOptions = [],
        ?EventDispatcherInterface $dispatcher = null,
    ): Messaging {
        $client = new Client(['handler' => $handler, ...$clientOptions]);
        $converter = new MessagingApiExceptionConverter();

        return new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
            $dispatcher,
        );
    }

    /**
     * @param callable(): void $callback
     */
    private function withExceptionArgs(#[SensitiveParameter] callable $callback): void
    {
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $callback();
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    private function assertTraceRedacts(Throwable $exception, string ...$secrets): void
    {
        for ($current = $exception; $current instanceof Throwable; $current = $current->getPrevious()) {
            $dumped = $current->getMessage()."\n".print_r($current->getTrace(), true);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, $dumped);
            }
        }
    }
}

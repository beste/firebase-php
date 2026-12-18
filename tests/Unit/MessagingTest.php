<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\Messaging\NotFound;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use stdClass;
use TypeError;
use UnexpectedValueException;

use function array_fill;
use function array_keys;
use function count;
use function max;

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

        $client = new Client(['handler' => new MockHandler([
            new Response(200, [], '{"name":"message-id"}'),
        ])]);

        $exceptionConverter = new MessagingApiExceptionConverter();

        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $exceptionConverter),
            $exceptionConverter,
            $dispatcher,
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
        $stack = HandlerStack::create(new MockHandler());
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $exceptionConverter = new MessagingApiExceptionConverter();

        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $exceptionConverter),
            $exceptionConverter,
        );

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

        $client = new Client(['handler' => $stack]);
        $apiClient = new AppInstanceApiClient($client, new MessagingApiExceptionConverter());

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
    }

    public function testClientSideValidationRejectsEmptyTargetsAndTokenLists(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler())]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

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
        $mock = new MockHandler([
            // sendMulticast: 1 success, 1 invalid token failure
            new Response(200, [], '{"name":"projects/p/messages/1"}'),
            new Response(400, [], '{"error":{"status":"INVALID_ARGUMENT","message":"The registration token is not a valid FCM registration token"}}'),
            // subscribeToTopics: ok, error, unknown
            new Response(200, [], '{"results":[{},{"error":"NOT_FOUND"},{"unexpected":true}]}'),
            // unsubscribeFromAllTopics: getAppInstance + batchRemove
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
            // getAppInstance NotFound & generic error
            new Response(404, [], '{"error":"No information found about this instance id."}'),
            new Response(400, [], '{"error":"InvalidToken"}'),
        ]);

        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $report = $messaging->sendMulticast(CloudMessage::new(), ['valid', 'invalid']);
        $this->assertTrue($report->hasFailures());
        $this->assertFalse($report->successes()->hasFailures());
        $this->assertCount(1, $report->successes());
        $this->assertCount(1, $report->failures());
        $this->assertSame(['invalid'], $report->invalidTokens());

        $sub = $messaging->subscribeToTopic('news', ['t1', 't2', 't3']);
        $this->assertSame(['news' => ['t1' => 'OK', 't2' => 'NOT_FOUND', 't3' => 'UNKNOWN']], $sub);

        $unsub = $messaging->unsubscribeFromAllTopics('t1');
        $this->assertArrayHasKey('t1', $unsub);
        $this->assertContains('news', $unsub['t1']);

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
        $sentRequests = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"name":"projects/p/messages/1"}')]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$sentRequests): RequestInterface {
            $sentRequests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $message = CloudMessage::fromArray(['topic' => 'test', ...$messageData]);
        $messaging->send($message);

        $this->assertCount(1, $sentRequests);
        $body = Json::decode((string) $sentRequests[0]->getBody(), true);
        $this->assertSame($expectedPushType, $body['message']['apns']['headers']['apns-push-type'] ?? null);

        if ($expectContentAvailable) {
            $this->assertSame(1, $body['message']['apns']['payload']['aps']['content-available'] ?? null);
        } else {
            $this->assertArrayNotHasKey('content-available', $body['message']['apns']['payload']['aps'] ?? []);
        }
    }

    public function testItLeavesApnsUntouchedWhenMessageHasNeitherNotificationNorData(): void
    {
        $sentRequests = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"name":"projects/p/messages/1"}')]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$sentRequests): RequestInterface {
            $sentRequests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $messaging->send(CloudMessage::fromArray(['topic' => 'test']));

        $this->assertCount(1, $sentRequests);
        $body = Json::decode((string) $sentRequests[0]->getBody(), true);
        $this->assertSame(['topic' => 'test'], $body['message']);
    }

    public function testSendValidationAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            // send() with condition target
            new Response(200, [], '{"name":"projects/p/messages/cond"}'),
            // sendAll() default validateOnly=false
            new Response(200, [], '{"name":"projects/p/messages/all"}'),
            // sendMulticast() default validateOnly=false
            new Response(200, [], '{"name":"projects/p/messages/mc"}'),
            // send() with nested stdClass in APNs payload
            new Response(200, [], '{"name":"projects/p/messages/apns"}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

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

        try {
            $messaging->send(['topic' => 'test', 'data' => ['from' => 'reserved']]);
            $this->fail('Expected InvalidArgumentException for reserved data key.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        try {
            $messaging->send(['topic' => 'test', 'notification' => ['title' => 123]]);
            $this->fail('Expected TypeError for invalid notification title.');
        } catch (TypeError) {
            // Expected
        }

        try {
            $messaging->sendAll([
                CloudMessage::new()->withToken('valid')->withData(['k' => 'v']),
                CloudMessage::new()->withToken('valid')->withNotification(['title' => "\xFF"]),
            ]);
            $this->fail('Expected UnexpectedValueException for malformed UTF-8 in batch.');
        } catch (UnexpectedValueException) {
            // Expected
        }

        try {
            $messaging->sendMulticast(CloudMessage::new()->withData(['k' => 'v']), ['valid', "\xFF"]);
            $this->fail('Expected UnexpectedValueException for malformed UTF-8 token.');
        } catch (UnexpectedValueException) {
            // Expected
        }

        try {
            $messaging->sendAll([['token' => 'valid'], ['topic' => 'bad name']]);
            $this->fail('Expected an invalid topic to stop the whole batch.');
        } catch (InvalidArgument) {
            // Expected
        }

        $this->assertCount($countBeforeErrors, $requests);
    }

    public function testTopicAndAppInstanceRequestsSendExpectedEndpointsAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            // subscribeToTopics(['news', 'sports'], ['t1']) -> 1 ok, 1 rejected
            new Response(200, [], '{"results":[{}]}'),
            new ConnectException('network down', new Request('POST', '/iid/v1:batchAdd')),
            // unsubscribeFromTopic('news', 't1')
            new Response(200, [], '{"results":[{}]}'),
            // unsubscribeFromAllTopics(['t1', 't2']): 2 async GETs, then 2 batchRemoves
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"rel":{"topics":{"sports":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
            new Response(200, [], '{"results":[{}]}'),
            // getAppInstance('valid_token')
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $subscribed = $messaging->subscribeToTopics(['news', 'sports'], ['t1']);
        $this->assertSame(['news' => ['t1' => 'OK'], 'sports' => 'network down'], $subscribed);
        $this->assertSame('/iid/v1:batchAdd', $requests[0]->getUri()->getPath());
        $this->assertSame(
            ['to' => '/topics/news', 'registration_tokens' => ['t1']],
            Json::decode((string) $requests[0]->getBody(), true),
        );

        $unsubscribed = $messaging->unsubscribeFromTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'OK']], $unsubscribed);
        $this->assertSame('/iid/v1:batchRemove', $requests[2]->getUri()->getPath());
        $this->assertSame(
            ['to' => '/topics/news', 'registration_tokens' => ['t1']],
            Json::decode((string) $requests[2]->getBody(), true),
        );

        $unsubscribedAll = $messaging->unsubscribeFromAllTopics(['t1', 't2']);
        $this->assertSame(['t1', 't2'], array_keys($unsubscribedAll));
        $this->assertContains('news', $unsubscribedAll['t1']);
        $this->assertContains('sports', $unsubscribedAll['t2']);
        $this->assertSame('/iid/t1?details=true', (string) $requests[3]->getUri());
        $this->assertSame('/iid/t2?details=true', (string) $requests[4]->getUri());

        $instance = $messaging->getAppInstance('valid_token');
        $this->assertSame('valid_token', $instance->registrationToken()->value());
        $this->assertSame('/iid/valid_token?details=true', (string) $requests[7]->getUri());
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

    public function testCustomMessageIsSentToTheReportedTarget(): void
    {
        $message = new class implements Message {
            public int $calls = 0;

            /** @return array{token: string, android: object} */
            public function jsonSerialize(): array
            {
                return ['token' => ++$this->calls === 1 ? 'first' : 'second', 'android' => (object) []];
            }
        };
        $mock = new MockHandler([new Response(200, [], '{"name":"sent"}')]);
        $report = $this->messagingWithResponses($mock)->sendAll([$message])->getItems()[0];
        $this->assertSame(1, $message->calls);
        $this->assertSame('first', $report->target()->value());
        $this->assertSame($message, $report->message());
        $this->assertSame('{"message":{"token":"first","android":{}}}', (string) $mock->getLastRequest()?->getBody());
    }

    /** @param array<string, mixed> $fields */
    #[TestWith([['notification' => ['title' => 'Hi']]])]
    #[TestWith([['data' => ['key' => 'value']]])]
    #[TestWith([[]])]
    public function testSendingAValidatedMessageKeepsTheValidatedRecipient(array $fields): void
    {
        $message = new class implements Message {
            /** @var array<string, mixed> */
            public array $payload = [];

            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                return $this->payload;
            }
        };
        $message->payload = ['token' => 'first', 'android' => (object) [], ...$fields];
        $mock = new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]);
        $messaging = $this->messagingWithResponses($mock);
        $report = $messaging->sendAll([$message], true)->successes()->getItems()[0];
        $validated = Json::decode((string) $mock->getLastRequest()?->getBody(), false);
        $this->assertInstanceOf(stdClass::class, $validated);
        $this->assertSame('first', $report->target()->value());

        $message->payload['token'] = 'second';
        $reported = $report->message();
        $this->assertInstanceOf(Message::class, $reported);
        $messaging->send($reported);
        $this->assertSame(Json::encode(['message' => $validated->message]), (string) $mock->getLastRequest()?->getBody());
    }

    public function testEmptyCustomMessageRemainsAJsonObject(): void
    {
        $message = new class implements Message {
            public function jsonSerialize(): stdClass
            {
                return new stdClass();
            }
        };
        $mock = new MockHandler([
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(200, [], '{"name":"retried"}'),
        ]);
        $messaging = $this->messagingWithResponses($mock);
        $retry = $messaging->sendAll([$message])->failures()->getItems()[0]->message();
        $this->assertSame('{"message":{}}', (string) $mock->getLastRequest()?->getBody());
        $this->assertInstanceOf(Message::class, $retry);
        $messaging->sendAll([$retry]);
        $this->assertSame('{"message":{}}', (string) $mock->getLastRequest()?->getBody());
    }

    /** @param array<string, mixed> $fields */
    #[TestWith([['notification' => ['title' => 'Hi']]])]
    #[TestWith([['data' => ['key' => 'value']]])]
    #[TestWith([[]])]
    public function testRetryingACustomMessageUsesTheOriginalRecipient(array $fields): void
    {
        $message = new class($fields) implements Message {
            public int $calls = 0;

            /** @param array<string, mixed> $fields */
            public function __construct(private readonly array $fields)
            {
            }

            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                ++$this->calls;

                return ['token' => 'token'.$this->calls, 'android' => (object) [], ...$this->fields];
            }
        };
        $mock = new MockHandler([
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(200, [], '{"name":"retried"}'),
        ]);
        $messaging = $this->messagingWithResponses($mock);
        $failure = $messaging->sendAll([$message])->failures()->getItems()[0];
        $body = (string) $mock->getLastRequest()?->getBody();
        $this->assertSame('token1', $failure->target()->value());

        $retry = $failure->message();
        $this->assertInstanceOf(Message::class, $retry);
        $this->assertSame('token1', $retry->jsonSerialize()['token']);
        $messaging->send($retry);
        $this->assertSame($body, (string) $mock->getLastRequest()?->getBody());
        $this->assertSame(1, $message->calls);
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
            /** @return array<string, mixed> */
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
        $message = new class implements Message {
            /** @return array<string, mixed> */
            public function jsonSerialize(): array
            {
                return ['token' => 'second', 'data' => ['key' => 'value'], 'apns' => ['payload' => ['aps' => 'broken']]];
            }
        };
        $mock = new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]);

        try {
            $this->messagingWithResponses($mock)->sendAll([['token' => 'first'], $message]);
            $this->fail('Expected invalid aps to stop the whole batch.');
        } catch (InvalidArgument $e) {
            $this->assertStringContainsString('apns.payload.aps', $e->getMessage());
            $this->assertNull($mock->getLastRequest());
        }
    }

    public function testTokenValidationSkipsInconclusiveResultsWithoutSendingMessages(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{}'),
            new Response(404, [], '{"error":{"message":"Requested entity was not found."}}'),
            new ConnectException('offline', new Request('POST', '/messages:send')),
            new Response(400, [], '{"error":{"message":"The registration token is not a valid FCM registration token"}}'),
        ]);

        $result = $this->messagingWithResponses($mock)->validateRegistrationTokens(['first', 'second', 'third', 'fourth']);

        $this->assertSame(['valid' => ['first'], 'unknown' => ['second'], 'invalid' => ['fourth']], $result);
        $this->assertTrue(Json::decode((string) $mock->getLastRequest()?->getBody(), true)['validate_only']);
    }

    public function testValidationReportRetainsInconclusiveTokenChecks(): void
    {
        $mock = new MockHandler([
            new Response(200, [], '{}'),
            new ConnectException('offline', new Request('POST', '/messages:send')),
        ]);
        $report = $this->messagingWithResponses($mock)->sendMulticast([], ['first', 'second'], validateOnly: true);

        $this->assertSame(['first'], $report->validTokens());
        $this->assertSame([], $report->invalidTokens());
        $this->assertSame([], $report->unknownTokens());
        $failure = $report->failures()->getItems()[0];
        $this->assertSame('second', $failure->target()->value());
        $this->assertInstanceOf(ApiConnectionFailed::class, $failure->error());
    }

    public function testFailedLookupDoesNotPreventRemovingOtherTokensFromTopics(): void
    {
        $mock = new MockHandler([
            new ConnectException('offline', new Request('GET', '/iid/first')),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
        ]);

        $result = $this->messagingWithResponses($mock)->unsubscribeFromAllTopics(['first', 'second']);

        $this->assertIsString($result['first']);
        $this->assertStringContainsString('offline', $result['first']);
        $this->assertSame(['news'], $result['second']);
        $this->assertSame(['second'], Json::decode((string) $mock->getLastRequest()?->getBody(), true)['registration_tokens']);
    }

    public function testFailedTopicRemovalsAreReportedPerToken(): void
    {
        $lookup = new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}');
        $mock = new MockHandler([
            $lookup,
            $lookup,
            new Response(200, [], '{"results":[{"error":"INTERNAL"}]}'),
            new ConnectException('offline', new Request('POST', '/iid/v1:batchRemove')),
        ]);
        $this->assertSame(
            ['t1' => 'news: INTERNAL', 't2' => 'news: offline'],
            $this->messagingWithResponses($mock)->unsubscribeFromAllTopics(['t1', 't2']),
        );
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

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCustomMessageKeepsEmptyObjectsWhenAddingApnsDefaults(bool $alert): void
    {
        $message = new readonly class($alert) implements Message {
            public function __construct(private bool $alert)
            {
            }

            /** @return array<string, mixed> */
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
    public function testTopicChangesWaitForTheFirstBatchAndMergeResults(bool $subscribe): void
    {
        $limit = AppInstanceApiClient::MAX_CONCURRENT_REQUESTS;
        $topics = [];
        for ($i = 0; $i <= $limit; ++$i) {
            $topics[] = 'topic'.$i;
        }

        $state = new class {
            public int $completed = 0;

            public ?int $beforeSecondBatch = null;
        };
        $responses = array_fill(0, $limit, new Response(200, [], '{"results":[{}]}'));
        $responses[] = static function () use ($state): Response {
            $state->beforeSecondBatch = $state->completed;

            return new Response(200, [], '{"results":[{"error":"INTERNAL"}]}');
        };
        $mock = new MockHandler($responses, static function () use ($state): void {
            ++$state->completed;
        });

        $messaging = $this->messagingWithResponses($mock);
        $result = $subscribe
            ? $messaging->subscribeToTopics($topics, 'token')
            : $messaging->unsubscribeFromTopics($topics, 'token');

        $this->assertSame($limit, $state->beforeSecondBatch);
        $this->assertCount(count($topics), $result);
        $this->assertSame(['token' => 'OK'], $result['topic0']);
        $this->assertSame(['token' => 'INTERNAL'], $result['topic'.$limit]);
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

            /** @var list<string> */
            public array $requestedTopics = [];
        };

        $handler = static function (RequestInterface $request) use ($state): PromiseInterface {
            ++$state->started;
            ++$state->inFlight;
            $state->peakInFlight = max($state->peakInFlight, $state->inFlight);

            /** @var array{to: string} $body */
            $body = Json::decode((string) $request->getBody(), true);
            $state->requestedTopics[] = $body['to'];

            $promise = new Promise(static function () use (&$promise, $state): void {
                --$state->inFlight;
                if ($promise instanceof Promise) {
                    $promise->resolve(new Response(200, [], '{"results":[{}]}'));
                }
            });

            return $promise;
        };

        $client = new Client(['handler' => HandlerStack::create($handler)]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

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

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testBatchSendPreservesSuccessfulResultWhenAnotherResponseIsMalformed(bool $malformedSecond, bool $multicast): void
    {
        $responses = $malformedSecond
            ? [new Response(200, [], '{"name":"sent"}'), new Response(200, [], '<html>bad gateway</html>')]
            : [new Response(200, [], '<html>bad gateway</html>'), new Response(200, [], '{"name":"sent"}')];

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
        $this->assertCount(2, $report);
        $this->assertCount(1, $report->successes());
        $this->assertCount(1, $report->failures());
        $this->assertSame([], $report->invalidTokens());
        $this->assertSame([], $report->unknownTokens());

        $items = $report->getItems();
        $this->assertSame('tok-1', $items[0]->target()->value());
        $this->assertSame('tok-2', $items[1]->target()->value());

        $successItem = $malformedSecond ? $items[0] : $items[1];
        $failureItem = $malformedSecond ? $items[1] : $items[0];

        $this->assertTrue($successItem->isSuccess());
        $this->assertSame(['name' => 'sent'], $successItem->result());
        $this->assertTrue($failureItem->isFailure());
        $this->assertInstanceOf(MessagingError::class, $failureItem->error());
        $this->assertFalse($failureItem->messageTargetWasInvalid());
        $this->assertFalse($failureItem->messageWasSentToUnknownToken());
    }

    #[TestWith([200, 'null', MessagingError::class])]
    #[TestWith([400, 'null', InvalidMessage::class])]
    public function testBatchSendPreservesSuccessfulResultOnJsonScalarResponses(int $status, string $body, string $expectedError): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"sent"}'),
            new Response($status, [], $body),
        ], $requests);

        $report = $messaging->sendAll([
            CloudMessage::new()->withToken('tok-1'),
            CloudMessage::new()->withToken('tok-2'),
        ]);

        $this->assertCount(2, $requests);
        $this->assertCount(1, $report->successes());
        $this->assertCount(1, $report->failures());
        $this->assertInstanceOf($expectedError, $report->getItems()[1]->error());
    }

    public function testSingleSendConvertsMalformedSuccessAndScalarErrorResponses(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '<html>bad gateway</html>'),
            new Response(200, [], 'null'),
            new Response(400, [], '"bad request"'),
        ]));

        try {
            $messaging->send(CloudMessage::new()->withToken('tok-1'));
            $this->fail('Expected MessagingError on HTML response.');
        } catch (MessagingError) {
            // Expected
        }

        try {
            $messaging->send(CloudMessage::new()->withToken('tok-1'));
            $this->fail('Expected MessagingError on null JSON response.');
        } catch (MessagingError) {
            // Expected
        }

        try {
            $messaging->send(CloudMessage::new()->withToken('tok-1'));
            $this->fail('Expected InvalidMessage on scalar JSON error response.');
        } catch (InvalidMessage $e) {
            $this->assertSame([], $e->errors());
        }
    }

    public function testNumericTopicsAreSupportedInLookupAndRemoval(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '{"rel":{"topics":{"123":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"rel":{"topics":{"123":{"addDate":"2026-01-01"}}}}'),
            new Response(200, [], '{"results":[{}]}'),
        ]));

        $instance = $messaging->getAppInstance('token-1');
        $this->assertTrue($instance->isSubscribedToTopic('123'));

        $removed = $messaging->unsubscribeFromAllTopics('token-1');
        $this->assertSame(['token-1' => ['123']], $removed);
    }

    public function testMalformedTopicMapsDoNotUnsubscribeArbitraryTopicsWhileTopicZeroWorks(): void
    {
        /** @var list<RequestInterface> $listRequests */
        $listRequests = [];
        $listMessaging = $this->recordingMessaging([
            new Response(200, [], '{"rel":{"topics":["news"]}}'),
            new Response(200, [], '{"rel":{"topics":"news"}}'),
        ], $listRequests);

        $listResult = $listMessaging->unsubscribeFromAllTopics('token-1');
        $this->assertIsString($listResult['token-1']);
        $this->assertCount(1, $listRequests);

        try {
            $listMessaging->getAppInstance('token-1');
            $this->fail('Expected MessagingError on string topics.');
        } catch (MessagingError) {
            // Expected
        }

        /** @var list<RequestInterface> $zeroRequests */
        $zeroRequests = [];
        $zeroMessaging = $this->recordingMessaging([
            new Response(200, [], '{"rel":{"topics":{"0":{}}}}'),
            new Response(200, [], '{"results":[{}]}'),
        ], $zeroRequests);

        $zeroResult = $zeroMessaging->unsubscribeFromAllTopics('token-1');
        $this->assertSame(['token-1' => ['0']], $zeroResult);
        $this->assertCount(2, $zeroRequests);
        $this->assertSame(['to' => '/topics/0', 'registration_tokens' => ['token-1']], Json::decode((string) $zeroRequests[1]->getBody(), true));
    }

    public function testValidateRegistrationTokensTreatsJsonListsAsInconclusive(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], '[]'),
            new Response(200, [], '[1]'),
            new Response(200, [], '{}'),
        ]));

        $result = $messaging->validateRegistrationTokens(['t1', 't2', 't3']);

        $this->assertSame([
            'valid' => ['t3'],
            'unknown' => [],
            'invalid' => [],
        ], $result);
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

        $missingResults = $messaging->subscribeToTopic('news', 't1');
        $this->assertIsString($missingResults['news']);

        $nullResults = $messaging->subscribeToTopic('news', 't1');
        $this->assertIsString($nullResults['news']);

        $extraResults = $messaging->subscribeToTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'OK']], $extraResults);

        $shortResults = $messaging->subscribeToTopic('news', ['t1', 't2']);
        $this->assertSame(['news' => ['t1' => 'OK', 't2' => 'UNKNOWN']], $shortResults);

        $listEntry = $messaging->subscribeToTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $listEntry);

        $boolError = $messaging->subscribeToTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $boolError);

        $okError = $messaging->subscribeToTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $okError);

        $arrayError = $messaging->subscribeToTopic('news', 't1');
        $this->assertSame(['news' => ['t1' => 'UNKNOWN']], $arrayError);

        $nullPayload = $messaging->subscribeToTopic('news', 't1');
        $this->assertIsString($nullPayload['news']);
    }

    public function testGetAppInstanceConvertsMalformedResponseAndPreservesNonInvalidTokenErrors(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(200, [], 'null'),
            new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"not-a-date"}}}}'),
            new Response(503, [], '{"error":"unavailable"}'),
            new Response(400, [], '{"error":"InvalidToken"}'),
        ]));

        try {
            $messaging->getAppInstance('token-1');
            $this->fail('Expected MessagingError on null payload.');
        } catch (MessagingError) {
            // Expected
        }

        try {
            $messaging->getAppInstance('token-1');
            $this->fail('Expected MessagingError on invalid addDate.');
        } catch (MessagingError) {
            // Expected
        }

        try {
            $messaging->getAppInstance('token-1');
            $this->fail('Expected ServerUnavailable on HTTP 503.');
        } catch (ServerUnavailable) {
            // Expected
        }

        $this->expectException(InvalidArgument::class);
        $messaging->getAppInstance('token-1');
    }

    public function testSendWithNumericDataKeyEncodesDataAsJsonObject(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"sent"}'),
            new Response(200, [], '{"name":"sent"}'),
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
        $platformBody = Json::decode((string) $requests[2]->getBody(), false);
        $this->assertInstanceOf(stdClass::class, $platformBody);
        $message = $platformBody->message;
        $this->assertInstanceOf(stdClass::class, $message);
        $android = $message->android;
        $webpush = $message->webpush;
        $this->assertInstanceOf(stdClass::class, $android);
        $this->assertInstanceOf(stdClass::class, $webpush);
        $androidData = $android->data;
        $webpushData = $webpush->data;
        $this->assertInstanceOf(stdClass::class, $androidData);
        $this->assertInstanceOf(stdClass::class, $webpushData);
        $this->assertSame('a', $androidData->{'0'});
        $this->assertSame('w', $webpushData->{'0'});
    }

    public function testCustomMulticastMessageKeepsNormalizedDataMapsBetweenValidationAndReplay(): void
    {
        $customMessage = new class implements Message {
            /** @return array<string, mixed> */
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
            new Response(200, [], '{"name":"validated"}'),
            new Response(200, [], '{"name":"sent"}'),
        ], $requests);

        $report = $messaging->sendMulticast($customMessage, ['tok-1'], validateOnly: true);
        $replayMessage = $report->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $replayMessage);
        $messaging->send($replayMessage);

        $this->assertCount(2, $requests);
        $first = Json::decode((string) $requests[0]->getBody(), false);
        $second = Json::decode((string) $requests[1]->getBody(), false);
        $this->assertInstanceOf(stdClass::class, $first);
        $this->assertInstanceOf(stdClass::class, $second);

        foreach ([$first->message, $second->message] as $messagePayload) {
            $this->assertInstanceOf(stdClass::class, $messagePayload);
            $android = $messagePayload->android;
            $webpush = $messagePayload->webpush;
            $this->assertInstanceOf(stdClass::class, $android);
            $this->assertInstanceOf(stdClass::class, $webpush);
            $androidData = $android->data;
            $webpushData = $webpush->data;
            $this->assertInstanceOf(stdClass::class, $androidData);
            $this->assertInstanceOf(stdClass::class, $webpushData);
            $this->assertSame('y', $androidData->{'0'});
            $this->assertSame([], get_object_vars($webpushData));
        }
    }

    public function testSendStillFailsWhenClientDisablesHttpErrors(): void
    {
        $client = new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(403, [], '{"error":{"message":"Denied"}}'),
                new Response(401, [], '{"error":{"message":"Request had invalid authentication credentials. Expected OAuth 2 access token"}}'),
            ])),
            'http_errors' => false,
        ]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $result = $messaging->validateRegistrationTokens(['tok-1', 'tok-2']);
        $this->assertSame(['valid' => [], 'unknown' => [], 'invalid' => []], $result);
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

    public function testWholeTopicErrorMessageOkIsStillReportedAsFailure(): void
    {
        $client = new Client([
            'handler' => new MockHandler([
                new Response(200, [], '{"rel":{"topics":{"news":{"addDate":"2026-01-01"}}}}'),
                new Response(403, [], '{"error":{"message":"OK"}}'),
            ]),
        ]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $result = $messaging->unsubscribeFromAllTopics('token-1');
        $this->assertSame(['token-1' => 'news: OK'], $result);
    }

    public function testTopicAndUnsubscribeResultsAreSortedAndContinuePastFailures(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(403, [], '{"error":"Forbidden"}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{"results":[null,{}]}'),
            new Response(200, [], '{"rel":{}}'),
            new Response(200, [], '{"rel":{}}'),
        ]));

        $subscribed = $messaging->subscribeToTopics(['zeta', 'alpha', 'middle'], ['t1', 't2']);
        $this->assertSame(['alpha', 'middle', 'zeta'], array_keys($subscribed));
        $this->assertIsString($subscribed['zeta']);
        $this->assertIsString($subscribed['alpha']);
        $this->assertSame(['t1' => 'UNKNOWN', 't2' => 'OK'], $subscribed['middle']);

        $unsubscribed = $messaging->unsubscribeFromAllTopics(['t-b', 't-a']);
        $this->assertSame(['t-a', 't-b'], array_keys($unsubscribed));
        $this->assertSame(['t-a' => [], 't-b' => []], $unsubscribed);
    }

    public function testMessagingFailsOnHttp400WhenClientDisablesHttpErrors(): void
    {
        $client = new Client([
            'handler' => new MockHandler([
                new Response(400, [], '{"error":{"message":"INVALID_ARGUMENT"}}'),
                new Response(400, [], '{"error":"Bad Request"}'),
                new Response(400, [], '{"error":"Bad Request"}'),
            ]),
            'http_errors' => false,
        ]);
        $converter = new MessagingApiExceptionConverter();
        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );

        $report = $messaging->sendAll([CloudMessage::new()->withToken('tok-1')]);
        $this->assertCount(1, $report->failures());
        $this->assertInstanceOf(InvalidMessage::class, $report->getItems()[0]->error());

        $topicResult = $messaging->subscribeToTopic('news', 'tok-1');
        $this->assertIsString($topicResult['news']);

        $this->expectException(InvalidArgument::class);
        $messaging->getAppInstance('tok-1');
    }

    public function testObjectMessageNormalizesEmptyDataListAndReusesMessageSnapshotOnReplay(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $messaging = $this->recordingMessaging([
            new Response(200, [], '{"name":"sent-1"}'),
            new Response(200, [], '{"name":"sent-2"}'),
        ], $requests);

        $message = new class implements Message {
            public function jsonSerialize(): stdClass
            {
                return (object) ['token' => 'tok-1', 'data' => []];
            }
        };

        $first = $messaging->sendAll([$message], true);
        $this->assertStringContainsString('"data":{}', (string) $requests[0]->getBody());

        $replay = $first->getItems()[0]->message();
        $this->assertInstanceOf(Message::class, $replay);

        $second = $messaging->sendAll([$replay], true);
        $this->assertSame($replay, $second->getItems()[0]->message());
    }

    /**
     * @param list<Response> $responses
     * @param list<RequestInterface> $requests
     */
    private function recordingMessaging(array $responses, array &$requests): Messaging
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $client = new Client(['handler' => $stack]);
        $converter = new MessagingApiExceptionConverter();

        return new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );
    }

    private function messagingWithResponses(MockHandler $mock): Messaging
    {
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $converter = new MessagingApiExceptionConverter();

        return new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $converter),
            $converter,
        );
    }
}

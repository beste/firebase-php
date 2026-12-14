<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Messaging\ApiClient;
use Kreait\Firebase\Messaging\AppInstance;
use Kreait\Firebase\Messaging\AppInstanceApiClient;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Event\MessagesSent;
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\RequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use TypeError;
use UnexpectedValueException;

use function array_keys;
use function count;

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
}

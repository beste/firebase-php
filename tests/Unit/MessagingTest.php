<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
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
        $client = new Client(['handler' => new MockHandler()]);
        $exceptionConverter = new MessagingApiExceptionConverter();

        $messaging = new Messaging(
            new ApiClient($client, 'project-id', new RequestFactory(new HttpFactory(), new HttpFactory())),
            new AppInstanceApiClient($client, $exceptionConverter),
            $exceptionConverter,
        );

        $this->expectException(InvalidArgument::class);

        $messaging->getAppInstance($token); // @phpstan-ignore argument.type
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
}

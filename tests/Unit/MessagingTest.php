<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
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
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\RequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Throwable;

use function array_fill;
use function array_keys;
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

    public function testGetAppInstanceRedactsRegistrationTokenInExceptionTraces(): void
    {
        $tokenSentinel = 'secret-app-instance-token-sentinel';
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(503, [], '{"error":{"message":"Unavailable"}}'),
            new Response(200, [], '{malformed'),
            new Response(200, [], '{"rel":{"topics":{"bad name":{}}}}'),
            static function (RequestInterface $request): never {
                throw new ConnectException('cURL error 6 for '.$request->getUri(), $request);
            },
        ]));

        $this->withExceptionArgs(function () use ($messaging, $tokenSentinel): void {
            foreach ([0, 1, 2, 3] as $attempt) {
                try {
                    $messaging->getAppInstance($tokenSentinel);
                    $this->fail('Expected MessagingException on attempt #'.$attempt);
                } catch (MessagingException $e) {
                    $this->assertNull($e->getPrevious());
                    $this->assertTraceRedacts($e, $tokenSentinel);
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

    public function testEmptyBodyHttp429ReturnsStatusFallbackForTopicSubscriptions(): void
    {
        $messaging = $this->messagingWithResponses(new MockHandler([
            new Response(429, [], ''),
            new Response(429, [], ''),
        ]));

        $this->assertSame(['news' => 'HTTP 429 Too Many Requests'], $messaging->subscribeToTopic('news', 'tok-1'));
        $this->assertSame(['news' => 'HTTP 429 Too Many Requests'], $messaging->unsubscribeFromTopic('news', 'tok-1'));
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

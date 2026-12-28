<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Beste\Cache\InMemoryCache;
use Beste\Clock\FrozenClock;
use Beste\Json;
use Firebase\JWT\CachedKeySet;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\AppCheck;
use Kreait\Firebase\AppCheck\ApiClient;
use Kreait\Firebase\AppCheck\AppCheckTokenGenerator;
use Kreait\Firebase\AppCheck\AppCheckTokenVerifier;
use Kreait\Firebase\AppCheck\DebugToken;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Exception\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;

use function count;
use function ini_get;
use function ini_set;
use function parse_str;

/**
 * @internal
 */
final class DebugTokensTest extends TestCase
{
    use AssertsRedactedTraces;

    private const string APP_ID = '1:123456789:ios:abcdef';

    private const string TOKEN_NAME = 'projects/123456789/apps/1:123456789:ios:abcdef/debugTokens/token-id';

    private MockHandler $mock;

    /** @var list<RequestInterface> */
    private array $requests = [];

    private AppCheck $appCheck;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->requests = [];

        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->requests[] = $request;

            return $request;
        }));

        $client = new Client([
            'handler' => $stack,
            'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
        ]);

        $apiClient = new ApiClient($client, new AppCheckApiExceptionConverter());

        $this->appCheck = new AppCheck(
            $apiClient,
            new AppCheckTokenGenerator('client@example.com', 'unused', FrozenClock::fromUTC()),
            new AppCheckTokenVerifier(
                'project-id',
                new CachedKeySet('https://example.com/jwks', $client, new HttpFactory(), new InMemoryCache()),
                $apiClient,
            ),
        );
    }

    public function testCreateDebugTokenWithGivenToken(): void
    {
        $this->mock->append(new Response(200, [], Json::encode([
            'name' => self::TOKEN_NAME,
            'displayName' => 'CI',
            'updateTime' => '2026-11-23T10:00:00.123456Z',
        ])));

        $secret = '1d7e7c8a-4f1b-4c2e-9a3d-5b6c7d8e9f00';
        $debugToken = $this->appCheck->createDebugToken(self::APP_ID, 'CI', $secret);

        $this->assertSame(self::TOKEN_NAME, $debugToken->name);
        $this->assertSame('token-id', $debugToken->id);
        $this->assertSame('CI', $debugToken->displayName);
        $this->assertSame($secret, $debugToken->token);
        $this->assertSame('2026-11-23 10:00:00', $debugToken->updateTime?->format('Y-m-d H:i:s'));

        $request = $this->lastRequest();
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('application/json; UTF-8', $request->getHeaderLine('Content-Type'));
        $this->assertStringEndsWith('/apps/'.self::APP_ID.'/debugTokens', $request->getUri()->getPath());
        $this->assertSame(['displayName' => 'CI', 'token' => $secret], Json::decode((string) $request->getBody(), true));
    }

    public function testCreateDebugTokenGeneratesUuid4WhenNoTokenIsGiven(): void
    {
        $this->mock->append(new Response(200, [], Json::encode(['name' => self::TOKEN_NAME, 'displayName' => 'CI'])));

        $debugToken = $this->appCheck->createDebugToken(self::APP_ID, 'CI');

        /** @var array{token: string} $body */
        $body = Json::decode((string) $this->lastRequest()->getBody(), true);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $body['token']);
        $this->assertSame($body['token'], $debugToken->token);
        $this->assertNull($debugToken->updateTime);
    }

    public function testGetDebugToken(): void
    {
        $this->mock->append(new Response(200, [], Json::encode(['name' => self::TOKEN_NAME, 'displayName' => 'CI'])));

        $debugToken = $this->appCheck->getDebugToken(self::APP_ID, 'token-id');

        $this->assertSame('token-id', $debugToken->id);
        $this->assertNull($debugToken->token);

        $request = $this->lastRequest();
        $this->assertSame('GET', $request->getMethod());
        $this->assertStringEndsWith('/apps/'.self::APP_ID.'/debugTokens/token-id', $request->getUri()->getPath());
    }

    public function testListDebugTokensFollowsPagination(): void
    {
        $this->mock->append(
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME, 'displayName' => 'First']],
                'nextPageToken' => 'next',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'2', 'displayName' => 'Second']],
            ])),
        );

        $tokens = $this->appCheck->listDebugTokens(self::APP_ID);

        $this->assertCount(2, $tokens);
        $this->assertSame('First', $tokens[0]->displayName);
        $this->assertSame('Second', $tokens[1]->displayName);

        $this->assertSame('', $this->requests[0]->getUri()->getQuery());
        $this->assertSame('pageToken=next', $this->requests[1]->getUri()->getQuery());
    }

    public function testListDebugTokensWithEmptyResponse(): void
    {
        $this->mock->append(new Response(200, [], '{}'));

        $this->assertSame([], $this->appCheck->listDebugTokens(self::APP_ID));
    }

    public function testListDebugTokensRejectsRepeatedNextPageToken(): void
    {
        $this->mock->append(
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME, 'displayName' => 'First']],
                'nextPageToken' => 'page-2',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'2', 'displayName' => 'Second']],
                'nextPageToken' => 'page-2',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'3', 'displayName' => 'Unreachable']],
            ])),
        );

        try {
            $this->appCheck->listDebugTokens(self::APP_ID);
            $this->fail('Expected AppCheckError on repeated nextPageToken.');
        } catch (AppCheckError $e) {
            $this->assertSame('The App Check API returned a repeated nextPageToken.', $e->getMessage());
        }

        $this->assertCount(2, $this->requests);
        $this->assertCount(1, $this->mock);
    }

    public function testListDebugTokensRejectsCyclicNextPageTokens(): void
    {
        $this->mock->append(
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME, 'displayName' => 'First']],
                'nextPageToken' => 'page-2',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'2', 'displayName' => 'Second']],
                'nextPageToken' => 'page-3',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'3', 'displayName' => 'Third']],
                'nextPageToken' => 'page-2',
            ])),
            new Response(200, [], Json::encode([
                'debugTokens' => [['name' => self::TOKEN_NAME.'4', 'displayName' => 'Unreachable']],
            ])),
        );

        try {
            $this->appCheck->listDebugTokens(self::APP_ID);
            $this->fail('Expected AppCheckError on cyclic nextPageToken.');
        } catch (AppCheckError $e) {
            $this->assertSame('The App Check API returned a repeated nextPageToken.', $e->getMessage());
        }

        $this->assertCount(3, $this->requests);
        $this->assertCount(1, $this->mock);
    }

    public function testRejectsMalformedDebugTokenAndPaginationPayloads(): void
    {
        $this->mock->append(
            new Response(200, [], '{}'),
            new Response(200, [], '{"name":"'.self::TOKEN_NAME.'","displayName":123}'),
            new Response(200, [], '{"debugTokens":[],"nextPageToken":123}'),
            new Response(200, [], '{"debugTokens":"invalid"}'),
            new Response(200, [], '{"debugTokens":null}'),
            new Response(200, [], '{"debugTokens":{}}'),
        );

        foreach ([
            fn(): DebugToken => $this->appCheck->getDebugToken(self::APP_ID, 'token-id'),
            fn(): DebugToken => $this->appCheck->getDebugToken(self::APP_ID, 'token-id'),
            fn(): array => $this->appCheck->listDebugTokens(self::APP_ID),
            fn(): array => $this->appCheck->listDebugTokens(self::APP_ID),
            fn(): array => $this->appCheck->listDebugTokens(self::APP_ID),
            fn(): array => $this->appCheck->listDebugTokens(self::APP_ID),
        ] as $index => $call) {
            try {
                $call();
                $this->fail('Expected AppCheckError for case #'.$index);
            } catch (AppCheckError) {
                // Expected
            }
        }

        $this->assertCount(0, $this->mock);
    }

    public function testCreateTokenRejectsEmptyTokenOrTtl(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        $this->assertIsString($privateKey);

        $sentinel = 'secret-app-check-token-sentinel';
        $mock = new MockHandler([
            new Response(200, [], '{"token":"","ttl":"3600s"}'),
            new Response(200, [], '{"token":"'.$sentinel.'","ttl":""}'),
        ]);
        $client = new Client([
            'handler' => $mock,
            'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
        ]);
        $apiClient = new ApiClient($client, new AppCheckApiExceptionConverter());
        $appCheck = new AppCheck(
            $apiClient,
            new AppCheckTokenGenerator('client@example.com', $privateKey, FrozenClock::fromUTC()),
            new AppCheckTokenVerifier(
                'project-id',
                new CachedKeySet('https://example.com/jwks', $client, new HttpFactory(), new InMemoryCache()),
                $apiClient,
            ),
        );

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([0, 1] as $attempt) {
                try {
                    $appCheck->createToken(self::APP_ID);
                    $this->fail('Expected AppCheckError on attempt '.$attempt);
                } catch (AppCheckError $e) {
                    if ($attempt === 1) {
                        $sawRedactedArg = false;
                        for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
                            $this->assertStringNotContainsString($sentinel, $current->getMessage());
                            $this->assertTraceDoesNotContainSecret($current->getTrace(), $sentinel, $sawRedactedArg);
                        }
                        $this->assertTrue($sawRedactedArg);
                    }
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }

        $this->assertCount(0, $mock);
    }

    public function testCreateDebugTokenRedactsTokenInExceptionTracesOnMalformedResponse(): void
    {
        $requestSentinel = 'secret-debug-token-sentinel';
        $responseSentinel = 'secret-response-token-sentinel';
        $this->mock->append(
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], '{"token":"'.$responseSentinel.'"'),
            new Response(200, [], '{"token":"'.$responseSentinel.'","\u0000":"x"}'),
        );

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([0, 1, 2] as $attempt) {
                try {
                    $this->appCheck->createDebugToken(self::APP_ID, 'CI', $requestSentinel);
                    $this->fail('Expected AppCheckError on attempt '.$attempt);
                } catch (AppCheckError $e) {
                    $sawRedactedArg = false;

                    for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
                        $this->assertStringNotContainsString($requestSentinel, $current->getMessage());
                        $this->assertStringNotContainsString($responseSentinel, $current->getMessage());
                        $this->assertTraceDoesNotContainSecret($current->getTrace(), $requestSentinel, $sawRedactedArg);
                        $this->assertTraceDoesNotContainSecret($current->getTrace(), $responseSentinel, $sawRedactedArg);
                    }

                    $this->assertTrue($sawRedactedArg);
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }

        $this->assertCount(0, $this->mock);
    }

    public function testUpdateDebugToken(): void
    {
        $this->mock->append(new Response(200, [], Json::encode(['name' => self::TOKEN_NAME, 'displayName' => 'Renamed'])));

        $debugToken = $this->appCheck->updateDebugToken(self::APP_ID, 'token-id', 'Renamed');

        $this->assertSame('Renamed', $debugToken->displayName);

        $request = $this->lastRequest();
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('application/json; UTF-8', $request->getHeaderLine('Content-Type'));
        $this->assertStringEndsWith('/apps/'.self::APP_ID.'/debugTokens/token-id', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['updateMask' => 'displayName'], $query);
        $this->assertSame(['displayName' => 'Renamed'], Json::decode((string) $request->getBody(), true));
    }

    public function testDeleteDebugToken(): void
    {
        $this->mock->append(new Response(200, [], '{}'));

        $this->appCheck->deleteDebugToken(self::APP_ID, 'token-id');

        $request = $this->lastRequest();
        $this->assertSame('DELETE', $request->getMethod());
        $this->assertStringEndsWith('/apps/'.self::APP_ID.'/debugTokens/token-id', $request->getUri()->getPath());
    }

    public function testApiErrorsAreConverted(): void
    {
        $this->mock->append(new Response(403, [], Json::encode(['error' => ['message' => 'Denied']])));

        $this->expectException(PermissionDenied::class);

        $this->appCheck->createDebugToken(self::APP_ID, 'CI');
    }

    public function testNotFoundIsConvertedToAppCheckError(): void
    {
        $this->mock->append(new Response(404, [], Json::encode(['error' => ['message' => 'Not found']])));

        $this->expectException(AppCheckError::class);

        $this->appCheck->getDebugToken(self::APP_ID, 'missing');
    }

    public function testEmptyUpdateTimeIsTreatedAsNull(): void
    {
        $debugToken = DebugToken::fromArray([
            'name' => self::TOKEN_NAME,
            'displayName' => 'CI',
            'updateTime' => '',
        ]);

        $this->assertNull($debugToken->updateTime);
    }

    #[DataProvider('invalidAppIds')]
    public function testInvalidAppIdIsRejectedBeforeRequest(string $appId): void
    {
        foreach ([
            fn(): mixed => $this->appCheck->createToken($appId), // @phpstan-ignore argument.type
            fn(): mixed => $this->appCheck->createDebugToken($appId, 'CI'), // @phpstan-ignore argument.type
            fn(): mixed => $this->appCheck->getDebugToken($appId, 'token-id'), // @phpstan-ignore argument.type
            fn(): mixed => $this->appCheck->listDebugTokens($appId), // @phpstan-ignore argument.type
            fn(): mixed => $this->appCheck->updateDebugToken($appId, 'token-id', 'Renamed'), // @phpstan-ignore argument.type
            function () use ($appId): void {
                $this->appCheck->deleteDebugToken($appId, 'token-id'); // @phpstan-ignore argument.type
            },
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $this->requests);
            }
        }
    }

    #[DataProvider('invalidDebugTokenIds')]
    public function testInvalidDebugTokenIdIsRejectedBeforeRequest(string $debugTokenId): void
    {
        foreach ([
            fn(): mixed => $this->appCheck->getDebugToken(self::APP_ID, $debugTokenId), // @phpstan-ignore argument.type
            fn(): mixed => $this->appCheck->updateDebugToken(self::APP_ID, $debugTokenId, 'Renamed'), // @phpstan-ignore argument.type
            function () use ($debugTokenId): void {
                $this->appCheck->deleteDebugToken(self::APP_ID, $debugTokenId); // @phpstan-ignore argument.type
            },
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidArgumentException was not thrown.');
            } catch (InvalidArgumentException) {
                $this->assertSame([], $this->requests);
            }
        }
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function invalidAppIds(): Iterator
    {
        yield 'empty string' => [''];
        yield 'current dot segment' => ['.'];
        yield 'parent dot segment' => ['..'];
        yield 'path traversal' => ['../../1:999:ios:xyz/debugTokens/victim'];
        yield 'forward slash' => ['a/b'];
        yield 'query string' => ['id?query=string'];
        yield 'fragment' => ['id#fragment'];
        yield 'percent encoding' => ['%2e%2e'];
    }

    /**
     * @return Iterator<array<int, string>>
     */
    public static function invalidDebugTokenIds(): Iterator
    {
        yield from self::invalidAppIds();
        yield 'colon' => ['id:customVerb'];
    }

    private function lastRequest(): RequestInterface
    {
        $this->assertNotSame([], $this->requests);

        return $this->requests[count($this->requests) - 1];
    }
}

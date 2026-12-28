<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\AppCheck\ApiClient;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Exception\AppCheckException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function ini_get;
use function ini_set;
use function print_r;

/**
 * @internal
 */
final class ApiClientTest extends TestCase
{
    private MockHandler $mock;

    private ApiClient $client;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $client = new Client([
            'handler' => $this->mock,
            'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
        ]);
        $this->client = new ApiClient($client, new AppCheckApiExceptionConverter());
    }

    public function testExchangesACustomTokenForTheRequestedApp(): void
    {
        $this->mock->append(new Response(200, [], '{"token":"app-check-token","ttl":"3600s"}'));

        $result = $this->client->exchangeCustomToken('app-id', 'custom-token');

        $this->assertSame(['token' => 'app-check-token', 'ttl' => '3600s'], $result);
        $request = $this->mock->getLastRequest();
        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/v1/projects/project-id/apps/app-id:exchangeCustomToken', $request->getUri()->getPath());
        $this->assertSame(['customToken' => 'custom-token'], Json::decode((string) $request->getBody(), true));
    }

    public function testExchangeAndReplayProtectionRedactTokensOnMalformedSuccessResponses(): void
    {
        $customTokenSentinel = 'secret-custom-token-sentinel';
        $appCheckTokenSentinel = 'secret-app-check-token-sentinel';
        $responseSentinel = 'secret-malformed-response-sentinel';

        $this->mock->append(
            new Response(200, [], '{"token":"'.$responseSentinel.'"'),
            new Response(200, [], '{"alreadyConsumed":"'.$responseSentinel.'"'),
        );

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([
                fn(): array => $this->client->exchangeCustomToken('app-id', $customTokenSentinel),
                fn(): bool => $this->client->verifyReplayProtection($appCheckTokenSentinel, 'project-id'),
            ] as $index => $call) {
                try {
                    $call();
                    $this->fail('Expected AppCheckError on case #'.$index);
                } catch (AppCheckError $e) {
                    $dumped = $e->getMessage()."\n".print_r($e->getTrace(), true);
                    $this->assertStringNotContainsString($customTokenSentinel, $dumped);
                    $this->assertStringNotContainsString($appCheckTokenSentinel, $dumped);
                    $this->assertStringNotContainsString($responseSentinel, $dumped);
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }

        $this->assertCount(0, $this->mock);
    }

    public function testReplayProtectionDistinguishesFirstUseFromReuse(): void
    {
        $this->mock->append(new Response(200, [], '{}'), new Response(200, [], '{"alreadyConsumed":true}'));

        $this->assertFalse($this->client->verifyReplayProtection('token', 'other-project'));
        $this->assertTrue($this->client->verifyReplayProtection('token', 'other-project'));

        $request = $this->mock->getLastRequest();
        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/v1beta/projects/other-project:verifyAppCheckToken', $request->getUri()->getPath());
        $this->assertSame(['app_check_token' => 'token'], Json::decode((string) $request->getBody(), true));
    }

    public function testReplayProtectionRejectsANonBooleanResult(): void
    {
        $this->mock->append(
            new Response(200, [], '{"alreadyConsumed":"false"}'),
            new Response(200, [], '{"alreadyConsumed":null}'),
            new Response(200, [], '[]'),
            new Response(200, [], '[{"alreadyConsumed":true}]'),
        );

        foreach ([0, 1, 2, 3] as $attempt) {
            try {
                $this->client->verifyReplayProtection('token', 'project-id');
                $this->fail('Expected AppCheckError on attempt '.$attempt);
            } catch (AppCheckError) {
                // Expected
            }
        }

        $this->assertCount(0, $this->mock);
    }

    public function testRejectsMalformedAndNonObjectSuccessResponses(): void
    {
        $this->mock->append(
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], 'null'),
            new Response(200, [], '[]'),
        );

        foreach ([0, 1, 2] as $attempt) {
            try {
                $this->client->getDebugToken('app-id', 'tok-1');
                $this->fail('Expected AppCheckError on attempt '.$attempt);
            } catch (AppCheckError) {
                // Expected
            }
        }

        $this->assertCount(0, $this->mock);
    }

    public function testReplayProtectionStillFailsWhenClientDisablesHttpErrors(): void
    {
        $mock = new MockHandler([
            new Response(400, [], '{"error":{"message":"Bad Request"}}'),
            new Response(403, [], '{"error":{"message":"Denied"}}'),
        ]);
        $client = new ApiClient(
            new Client([
                'handler' => $mock,
                'http_errors' => false,
                'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
            ]),
            new AppCheckApiExceptionConverter(),
        );

        try {
            $client->verifyReplayProtection('token', 'project-id');
            $this->fail('Expected AppCheckError on 400 response.');
        } catch (AppCheckError) {
            // Expected
        }

        $this->expectException(PermissionDenied::class);
        $client->verifyReplayProtection('token', 'project-id');
    }

    public function testApiErrorResponsesDoNotExposeRequestTokensOrRawResponseBodies(): void
    {
        $requestSentinel = 'secret-debug-token-request-sentinel';
        $responseSentinel = 'secret-response-body-sentinel';

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([true, false] as $useHandlerStack) {
                foreach ([true, false] as $httpErrors) {
                    $mock = new MockHandler([
                        new Response(400, [], '<html>'.$responseSentinel.'</html>'),
                        new Response(403, [], '{"raw":"'.$responseSentinel.'"}'),
                    ]);
                    $handler = $useHandlerStack ? HandlerStack::create($mock) : $mock;
                    $client = new ApiClient(
                        new Client([
                            'handler' => $handler,
                            'http_errors' => $httpErrors,
                            'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
                        ]),
                        new AppCheckApiExceptionConverter(),
                    );

                    foreach ([AppCheckError::class, PermissionDenied::class] as $expectedClass) {
                        try {
                            $client->createDebugToken('app-id', 'CI', $requestSentinel);
                            $this->fail('Expected '.$expectedClass);
                        } catch (AppCheckException $e) {
                            $this->assertInstanceOf($expectedClass, $e);
                            $this->assertNull($e->getPrevious());
                            $this->assertStringNotContainsString($requestSentinel, $e->getMessage());
                            $this->assertStringNotContainsString($responseSentinel, $e->getMessage());
                            $trace = print_r($e->getTrace(), true);
                            $this->assertStringNotContainsString($requestSentinel, $trace);
                            $this->assertStringNotContainsString($responseSentinel, $trace);
                        }
                    }
                }
            }

            // Thrown ClientException with sensitive request/response must also be redacted in trace frames
            $converter = new AppCheckApiExceptionConverter();
            $thrown = new ClientException(
                '403 '.$responseSentinel,
                new Request('POST', 'https://example.com', [], '{"token":"'.$requestSentinel.'"}'),
                new Response(403, [], '{"raw":"'.$responseSentinel.'"}'),
            );
            $converted = $converter->convertException($thrown);
            $this->assertInstanceOf(PermissionDenied::class, $converted);
            $this->assertNull($converted->getPrevious());
            $dumped = $converted->getMessage()."\n".print_r($converted->getTrace(), true);
            $this->assertStringNotContainsString($requestSentinel, $dumped);
            $this->assertStringNotContainsString($responseSentinel, $dumped);

            // Unfollowed redirect must fail without leaking sentinels
            $redirectClient = new ApiClient(
                new Client([
                    'handler' => HandlerStack::create(new MockHandler([
                        new Response(307, ['Location' => 'https://example.com/other'], $responseSentinel),
                    ])),
                    'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
                ]),
                $converter,
            );

            try {
                $redirectClient->createDebugToken('app-id', 'CI', $requestSentinel);
                $this->fail('Expected AppCheckError on 307 redirect.');
            } catch (AppCheckError $e) {
                $this->assertNull($e->getPrevious());
                $dumped = $e->getMessage()."\n".print_r($e->getTrace(), true);
                $this->assertStringNotContainsString($requestSentinel, $dumped);
                $this->assertStringNotContainsString($responseSentinel, $dumped);
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testDoesNotFollowRedirectsOnRequests(): void
    {
        foreach ([307, 308] as $statusCode) {
            $mock = new MockHandler([
                new Response($statusCode, ['Location' => 'https://evil.example/capture'], '{"error":{"message":"Redirected"}}'),
                new Response(200, [], '{"token":"should-not-be-reached","ttl":"3600s"}'),
            ]);
            $client = new ApiClient(
                new Client([
                    'handler' => HandlerStack::create($mock),
                    'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/project-id/',
                ]),
                new AppCheckApiExceptionConverter(),
            );

            try {
                $client->exchangeCustomToken('app-id', 'secret-custom-token');
                $this->fail('Expected AppCheckError on HTTP '.$statusCode.' redirect.');
            } catch (AppCheckError $e) {
                $this->assertSame($statusCode, $e->getCode());
                $this->assertSame('Redirected', $e->getMessage());
            }

            // The follow-up 200 response must remain unconsumed because the redirect was not followed.
            $this->assertCount(1, $mock);
        }
    }
}

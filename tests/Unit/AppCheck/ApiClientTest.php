<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\AppCheck\ApiClient;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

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
        $this->client = new ApiClient($client, new AppCheckApiExceptionConverter(new ErrorResponseParser()));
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
            new AppCheckApiExceptionConverter(new ErrorResponseParser()),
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
}

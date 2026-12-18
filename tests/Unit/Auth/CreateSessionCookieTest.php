<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Auth;

use Beste\Clock\FrozenClock;
use DateInterval;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Auth\ApiClient;
use Kreait\Firebase\Auth\CreateSessionCookie;
use Kreait\Firebase\Auth\CreateSessionCookie\FailedToCreateSessionCookie;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CreateSessionCookieTest extends TestCase
{
    #[DataProvider('invalidTtls')]
    public function testInvalidTtlThrows(DateInterval|int $ttl): void
    {
        $this->expectException(InvalidArgumentException::class);

        CreateSessionCookie::forIdToken('id-token', null, $ttl, FrozenClock::fromUTC());
    }

    /**
     * @return Iterator<string, array{DateInterval|int}>
     */
    public static function invalidTtls(): Iterator
    {
        yield 'too short int' => [5];
        yield 'too long int' => [14 * 86400 + 1];
        yield 'too short DateInterval' => [new DateInterval('PT4M')];
        yield 'too long DateInterval' => [new DateInterval('P15D')];
    }

    public function testCreateSessionCookieSuccessAndErrors(): void
    {
        $clock = FrozenClock::fromUTC();
        $action = CreateSessionCookie::forIdToken('id-token', 'tenant-1', new DateInterval('PT5M'), $clock);
        $this->assertSame(300, $action->ttlInSeconds());

        $mock = new MockHandler([
            new Response(200, [], '{"sessionCookie":"cookie-value"}'),
            new Response(400, [], '{"error":{"message":"INVALID_ID_TOKEN"}}'),
            new Response(200, [], '{}'),
            new ConnectException('network down', new Request('POST', 'https://example.com')),
        ]);

        $httpClient = new Client(['handler' => $mock]);
        $apiClient = new ApiClient(
            'demo-project',
            'tenant-1',
            $httpClient,
            new GuzzleHandler('demo-project', $httpClient),
            $clock,
            new AuthApiExceptionConverter(new ErrorResponseParser()),
        );

        $this->assertSame('cookie-value', $apiClient->createSessionCookie('id-token', new DateInterval('PT5M')));

        foreach (['INVALID_ID_TOKEN', 'did not contain a session cookie', 'Connection error'] as $expected) {
            try {
                $apiClient->createSessionCookie('id-token', new DateInterval('PT5M'));
                $this->fail("Expected FailedToCreateSessionCookie containing '{$expected}'.");
            } catch (FailedToCreateSessionCookie $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }
}

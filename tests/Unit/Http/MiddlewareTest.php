<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Http;

use Beste\Json;
use Closure;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request;
use Iterator;
use Kreait\Firebase\Http\Middleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use UnexpectedValueException;

use function print_r;

/**
 * @internal
 */
final class MiddlewareTest extends TestCase
{
    private Closure $handler;

    protected function setUp(): void
    {
        $this->handler = static fn(RequestInterface $request): RequestInterface => $request;
    }

    #[DataProvider('jsonSuffixPaths')]
    public function testEnsureJsonSuffix(string $inputUrl, string $expectedPath): void
    {
        $middleware = Middleware::ensureJsonSuffix();
        $handlerClosure = $middleware($this->handler);

        $request = $handlerClosure(new Request('GET', $inputUrl));

        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertSame($expectedPath, $request->getUri()->getPath());
    }

    /**
     * @return Iterator<array{0: string, 1: string}>
     */
    public static function jsonSuffixPaths(): Iterator
    {
        yield 'empty path' => ['https://example.com', '/.json'];
        yield 'nested path' => ['https://example.com/foo/bar', '/foo/bar.json'];
        yield 'leading slashes collapsed' => ['https://example.com///foo', '/foo.json'];
        yield 'already has suffix' => ['https://example.com/foo.json', '/foo.json'];
    }

    public function testAddDatabaseAuthVariableOverridePreservesQueryAndTracksChanges(): void
    {
        $claims = (object) ['uid' => 'first-user'];
        $middleware = Middleware::addDatabaseAuthVariableOverride(['claims' => $claims]);
        $handlerClosure = $middleware($this->handler);

        $firstRequest = $handlerClosure(new Request('GET', 'https://example.com/items.json?shallow=true'));
        $this->assertInstanceOf(RequestInterface::class, $firstRequest);
        $firstQuery = Query::parse($firstRequest->getUri()->getQuery());
        $this->assertSame('true', $firstQuery['shallow'] ?? null);
        $this->assertSame(Json::encode(['claims' => ['uid' => 'first-user']]), $firstQuery['auth_variable_override'] ?? null);

        $claims->uid = 'second-user';
        $secondRequest = $handlerClosure(new Request('GET', 'https://example.com/items.json'));
        $this->assertInstanceOf(RequestInterface::class, $secondRequest);
        $secondQuery = Query::parse($secondRequest->getUri()->getQuery());
        $this->assertSame(Json::encode(['claims' => ['uid' => 'second-user']]), $secondQuery['auth_variable_override'] ?? null);
    }

    public function testAddDatabaseAuthVariableOverrideDoesNotLeakClaimsOnEncodingFailure(): void
    {
        $secret = 'SECRET-AUTH-OVERRIDE-CLAIM';
        $middleware = Middleware::addDatabaseAuthVariableOverride([
            'uid' => $secret,
            'invalid' => "\xB1\x31",
        ]);
        $handlerClosure = $middleware($this->handler);

        try {
            $handlerClosure(new Request('GET', 'https://example.com/items.json'));
            $this->fail('Expected UnexpectedValueException to be thrown');
        } catch (UnexpectedValueException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringNotContainsString($secret, print_r($e->getTrace(), true));
        }
    }
}

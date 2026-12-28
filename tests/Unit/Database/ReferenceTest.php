<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Database;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\Reference;
use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\PermissionDenied;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\OutOfRangeException;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
final class ReferenceTest extends TestCase
{
    private MockHandler $mock;

    private Database $database;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client(['handler' => $this->mock]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );
    }

    public function testPathNavigation(): void
    {
        $root = $this->database->getReference();
        $this->assertNull($root->getKey());
        $this->assertSame('', $this->database->getReference('   ')->getPath());
        $this->assertSame((string) $root, (string) $root->getChild('users')->getParent());
        $this->assertSame('', $root->getPath());
        $this->assertSame('https://project.firebaseio.com/', (string) $root);

        $child = $root->getChild('parent/key');
        $this->assertSame('key', $child->getKey());
        $this->assertSame('parent/key', $child->getPath());
        $this->assertSame('/parent/key', $child->getUri()->getPath());
        $this->assertSame('https://project.firebaseio.com/parent/key', (string) $child);
        $this->assertSame('https://project.firebaseio.com/parent/key/leaf', (string) $child->getChild('leaf'));
        $this->assertSame('parent', $child->getParent()->getPath());
        $this->assertSame('/', $child->getRoot()->getUri()->getPath());

        $fromUrl = $this->database->getReferenceFromUrl('https://project.firebaseio.com/parent/key');
        $this->assertSame('parent/key', $fromUrl->getPath());
    }

    public function testGetParentOfRootThrows(): void
    {
        $this->expectException(OutOfRangeException::class);
        $this->database->getReference('/')->getParent();
    }

    public function testGetReferenceFromMismatchedHostThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->database->getReferenceFromUrl('https://other.firebaseio.com/path');
    }

    public function testGetChildKeysReturnsKeysOrThrowsForScalar(): void
    {
        $this->mock->append(
            new Response(200, [], '{"a":true,"b":true}'),
            new Response(200, [], '"scalar"'),
        );

        $ref = $this->database->getReference('items');
        $this->assertSame('/items', $ref->getUri()->getPath());
        $this->assertSame(['a', 'b'], $ref->getChildKeys());

        $this->expectException(OutOfRangeException::class);
        $ref->getChildKeys();
    }

    #[TestWith(['snapshot'])]
    #[TestWith(['set'])]
    #[TestWith(['remove'])]
    public function testTransactionRejectsAnotherDatabase(string $operation): void
    {
        $other = new Database(
            new Uri('https://other.firebaseio.com'),
            new ApiClient(new Client(['handler' => $this->mock]), UrlBuilder::create('https://other.firebaseio.com'), new DatabaseApiExceptionConverter(new ErrorResponseParser())),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->database->runTransaction(function (Transaction $transaction) use ($operation, $other): void {
            $foreign = $other->getReference('users');
            if ($operation === 'snapshot') {
                $transaction->snapshot($foreign);

                return;
            }

            $this->mock->append(new Response(200, ['ETag' => 'local'], '{}'));
            $transaction->snapshot($this->database->getReference('users'));
            if ($operation === 'set') {
                $transaction->set($foreign, 'changed');
            } else {
                $transaction->remove($foreign);
            }
        });
    }

    public function testGetReferenceFromUrlRejectsMalformedUriWithSdkException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->database->getReferenceFromUrl('http://[invalid');
    }

    public function testMalformedResponsesThrowDatabaseError(): void
    {
        $this->mock->append(
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], '{}'),
            new Response(200, [], '{"name":null}'),
            new Response(200, [], '{"name":""}'),
            new Response(200, [], 'null'),
            new Response(200, [], 'null'),
            new Response(200, [], '{"name":"-N123"}'),
        );

        foreach ([
            fn(): mixed => $this->database->getReference('items')->getValue(),
            fn(): Reference => $this->database->getReference('items')->push(['a' => 1]),
            fn(): Reference => $this->database->getReference('items')->push(['a' => 1]),
            fn(): Reference => $this->database->getReference('items')->push(['a' => 1]),
            fn(): Reference => $this->database->getReference('items')->push(['a' => 1]),
            $this->database->getRuleSet(...),
        ] as $index => $call) {
            try {
                $call();
                $this->fail('Expected DatabaseError for case #'.$index);
            } catch (DatabaseError) {
                // Expected
            }
        }

        $this->assertSame('items/-N123', $this->database->getReference('items')->push(['a' => 1])->getPath());
        $this->assertCount(0, $this->mock);
    }

    public function testApiClientFailsOn400WhenClientDisablesHttpErrors(): void
    {
        $database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client([
                    'handler' => new MockHandler([new Response(400, [], '{"error":"Bad request"}')]),
                    'http_errors' => false,
                ]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        $this->expectException(DatabaseError::class);
        $database->getReference('items')->getValue();
    }

    public function testGetRejectsRedirectsEvenWhenClientAllowsRedirects(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://other.firebaseio.com/items.json']),
            new Response(200, [], '"redirected"'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client(['handler' => $stack]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        try {
            $database->getReference('items')->getValue();
            $this->fail('Expected DatabaseError on 302 redirect.');
        } catch (DatabaseError $e) {
            $this->assertSame(302, $e->getCode());
        }

        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0]->getMethod());
    }

    public function testUpdateEncodesEmptyAndIntegerKeyedArraysAsJsonObjects(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], '{}'),
            new Response(200, [], '{"0":"first","1":"second"}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client(['handler' => $stack]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        $ref = $database->getReference('items');
        $ref->update([]);
        $ref->update(['first', 'second']);

        $this->assertCount(2, $requests);
        $this->assertSame('PATCH', $requests[0]->getMethod());
        $this->assertSame('{}', (string) $requests[0]->getBody());
        $this->assertSame('PATCH', $requests[1]->getMethod());
        $this->assertSame('{"0":"first","1":"second"}', (string) $requests[1]->getBody());
    }

    public function testSetAndUpdateRulesIgnoreDiscardedResponseBodyAndStillRejectNon2xx(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(204),
            new Response(200, [], '<html>not json</html>'),
            new Response(500, [], '{"error":"Internal error"}'),
            new Response(403, [], '{"error":"Permission denied"}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client(['handler' => $stack]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        $ref = $database->getReference('items');
        $ref->set(['a' => 1]);
        $database->updateRules(RuleSet::private());

        $this->assertSame('PUT', $requests[0]->getMethod());
        $this->assertSame('{"a":1}', (string) $requests[0]->getBody());

        try {
            $ref->set(['a' => 2]);
            $this->fail('Expected DatabaseError on 500 response.');
        } catch (DatabaseError $e) {
            $this->assertSame(500, $e->getCode());
        }

        $this->expectException(PermissionDenied::class);
        $database->updateRules(RuleSet::private());
    }
}

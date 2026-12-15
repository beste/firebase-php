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
use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\ReferenceHasNotBeenSnapshotted;
use Kreait\Firebase\Exception\Database\TransactionFailed;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * @internal
 */
final class TransactionTest extends TestCase
{
    private MockHandler $mock;

    private Database $database;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->database = new Database(
            new Uri('https://project.firebaseio.com'),
            new ApiClient(
                new Client(['handler' => HandlerStack::create($this->mock)]),
                UrlBuilder::create('https://project.firebaseio.com'),
                new DatabaseApiExceptionConverter(new ErrorResponseParser()),
            ),
        );
    }

    public function testSetAndRemoveRequirePriorSnapshot(): void
    {
        $ref = $this->database->getReference('item');

        $this->expectException(ReferenceHasNotBeenSnapshotted::class);

        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->set($ref, 'value');
        });
    }

    public function testSetAndRemoveWrapPreconditionFailure(): void
    {
        $this->mock->append(
            new Response(200, ['ETag' => 'etag-1'], '"old"'),
            new Response(412, [], '{"error":"Precondition failed"}'),
            new Response(412, [], '{"error":"Precondition failed"}'),
        );

        $ref = $this->database->getReference('item');

        $this->database->runTransaction(function (Transaction $transaction) use ($ref): void {
            $this->assertSame('old', $transaction->snapshot($ref)->getValue());

            try {
                $transaction->set($ref, 'new');
                $this->fail('Expected TransactionFailed on set.');
            } catch (TransactionFailed $e) {
                $this->assertSame($ref, $e->getReference());
            }

            try {
                $transaction->remove($ref);
                $this->fail('Expected TransactionFailed on remove.');
            } catch (TransactionFailed $e) {
                $this->assertSame($ref, $e->getReference());
            }
        });
    }

    public function testSetWrapsMalformedSuccessResponseInTransactionFailed(): void
    {
        $this->mock->append(
            new Response(200, ['ETag' => 'etag-1'], '"old"'),
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], '<html>bad</html>'),
        );

        $ref = $this->database->getReference('item');

        try {
            $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
                $transaction->snapshot($ref);
                $transaction->set($ref, 'new');
            });
            $this->fail('Expected TransactionFailed on malformed write response.');
        } catch (TransactionFailed) {
            // Expected
        }

        $this->expectException(DatabaseError::class);
        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
        });
    }

    public function testTransactionPreservesChildPathsWithColons(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(200, ['ETag' => 'etag-1'], '"old"'),
            new Response(200, [], '"new"'),
            new Response(200, [], 'null'),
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
        $ref = $database->getReference('users:123');

        $database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->set($ref, 'new');
            $transaction->remove($ref);
        });

        $this->assertCount(3, $requests);
        $this->assertSame('/users:123', $requests[0]->getUri()->getPath());
        $this->assertSame('/users:123', $requests[1]->getUri()->getPath());
        $this->assertSame('/users:123', $requests[2]->getUri()->getPath());
    }

    public function testSnapshotRejectsMissingEtagHeader(): void
    {
        $this->mock->append(new Response(200, [], '"old"'));
        $ref = $this->database->getReference('item');

        $this->expectException(DatabaseError::class);
        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
        });
    }
}

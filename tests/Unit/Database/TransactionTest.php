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
use Throwable;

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

    public function testSetSucceedsOnEmptyOrMalformedSuccessResponseAndSnapshotStillValidates(): void
    {
        $this->mock->append(
            new Response(200, ['ETag' => 'etag-1'], '"old"'),
            new Response(204, ['ETag' => 'etag-2']),
            new Response(200, [], '<html>bad</html>'),
            new Response(200, ['ETag' => 'etag-3'], '<html>bad</html>'),
        );

        $ref = $this->database->getReference('item');

        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->set($ref, 'new-1');
            $transaction->set($ref, 'new-2');
        });

        $this->expectException(DatabaseError::class);
        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
        });
    }

    public function testSubsequentWritesUseUpdatedEtagFromResponse(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(200, ['ETag' => 'etag-1'], '"initial"'),
            new Response(200, ['ETag' => 'etag-2'], '"first"'),
            new Response(200, ['ETag' => 'etag-3'], '"second"'),
            new Response(200, ['ETag' => 'null_etag'], 'null'),
            new Response(200, ['ETag' => 'etag-4'], '"recreated"'),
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
        $ref = $database->getReference('item');

        $database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->set($ref, 'first');
            $transaction->set($ref, 'second');
            $transaction->remove($ref);
            $transaction->set($ref, 'recreated');
        });

        $this->assertCount(5, $requests);
        $this->assertSame('etag-1', $requests[1]->getHeaderLine('if-match'));
        $this->assertSame('true', $requests[1]->getHeaderLine('X-Firebase-ETag'));
        $this->assertSame('etag-2', $requests[2]->getHeaderLine('if-match'));
        $this->assertSame('true', $requests[2]->getHeaderLine('X-Firebase-ETag'));
        $this->assertSame('etag-3', $requests[3]->getHeaderLine('if-match'));
        $this->assertSame('true', $requests[3]->getHeaderLine('X-Firebase-ETag'));
        $this->assertSame('null_etag', $requests[4]->getHeaderLine('if-match'));
        $this->assertSame('true', $requests[4]->getHeaderLine('X-Firebase-ETag'));
    }

    public function testSuccessfulWriteWithoutResponseEtagClearsStaleEtag(): void
    {
        $this->mock->append(
            new Response(200, ['ETag' => 'etag-1'], '"initial"'),
            new Response(200, [], '"updated"'),
        );
        $ref = $this->database->getReference('item');

        $this->expectException(ReferenceHasNotBeenSnapshotted::class);

        $this->database->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->set($ref, 'updated');
            $transaction->set($ref, 'second');
        });
    }

    public function testSnapshotRejectsRedirectsEvenWhenClientAllowsRedirects(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(302, ['Location' => 'https://other.firebaseio.com/item.json']),
            new Response(200, ['ETag' => 'etag-1'], '"redirected"'),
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
        $ref = $database->getReference('item');

        try {
            $database->runTransaction(static function (Transaction $transaction) use ($ref): void {
                $transaction->snapshot($ref);
            });
            $this->fail('Expected DatabaseError on 302 redirect.');
        } catch (DatabaseError $e) {
            $this->assertSame(302, $e->getCode());
        }

        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0]->getMethod());
    }

    public function testSetAndRemoveRejectRedirectsEvenWhenClientAllowsRedirects(): void
    {
        foreach ([['PUT', 302], ['DELETE', 307]] as [$expectedMethod, $statusCode]) {
            /** @var list<RequestInterface> $requests */
            $requests = [];
            $mock = new MockHandler([
                new Response(200, ['ETag' => 'etag-1'], '"old"'),
                new Response($statusCode, ['Location' => 'https://other.firebaseio.com/item.json']),
                new Response(200, [], '<html>login</html>'),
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
            $ref = $database->getReference('item');

            try {
                $database->runTransaction(static function (Transaction $transaction) use ($ref, $expectedMethod): void {
                    $transaction->snapshot($ref);

                    if ($expectedMethod === 'PUT') {
                        $transaction->set($ref, 'new');
                    } else {
                        $transaction->remove($ref);
                    }
                });
                $this->fail("Expected TransactionFailed on {$statusCode} redirect.");
            } catch (TransactionFailed $e) {
                $this->assertSame($statusCode, $e->getPrevious()?->getCode());
            }

            $this->assertCount(2, $requests);
            $this->assertSame('GET', $requests[0]->getMethod());
            $this->assertSame($expectedMethod, $requests[1]->getMethod());
        }
    }

    public function testPreconditionFailedDoesNotExposeCurrentDatabaseValue(): void
    {
        $sentinel = 'secret-current-database-record-sentinel';

        foreach ([true, false] as $httpErrors) {
            $mock = new MockHandler([
                new Response(200, ['ETag' => 'etag-1'], '"old"'),
                new Response(412, [], '{"secret":"'.$sentinel.'"}'),
            ]);
            $database = new Database(
                new Uri('https://project.firebaseio.com'),
                new ApiClient(
                    new Client([
                        'handler' => HandlerStack::create($mock),
                        'http_errors' => $httpErrors,
                    ]),
                    UrlBuilder::create('https://project.firebaseio.com'),
                    new DatabaseApiExceptionConverter(new ErrorResponseParser()),
                ),
            );
            $ref = $database->getReference('item');

            try {
                $database->runTransaction(static function (Transaction $transaction) use ($ref): void {
                    $transaction->snapshot($ref);
                    $transaction->set($ref, 'new');
                });
                $this->fail('Expected TransactionFailed on 412 conflict.');
            } catch (TransactionFailed $e) {
                $this->assertStringNotContainsString($sentinel, $e->getMessage());
                $previous = $e->getPrevious();
                $this->assertInstanceOf(Throwable::class, $previous);
                $this->assertStringNotContainsString($sentinel, $previous->getMessage());
                $this->assertNull($previous->getPrevious());
            }
        }
    }

    public function testTransactionPreservesChildPathsWithColons(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $mock = new MockHandler([
            new Response(200, ['ETag' => 'etag-1'], '"old"'),
            new Response(200, ['ETag' => 'etag-2'], '"new"'),
            new Response(200, ['ETag' => 'null_etag'], 'null'),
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

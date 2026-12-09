<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Database;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\ReferenceHasNotBeenSnapshotted;
use Kreait\Firebase\Exception\Database\TransactionFailed;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\TestCase;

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
}

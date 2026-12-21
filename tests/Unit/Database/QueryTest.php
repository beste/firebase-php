<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\Reference;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\UnsupportedQuery;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function parse_str;

/**
 * @internal
 */
final class QueryTest extends TestCase
{
    private MockHandler $mock;

    /** @var list<RequestInterface> */
    private array $requests = [];

    private Reference $ref;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->requests = [];

        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->requests[] = $request;

            return $request;
        }));

        $apiClient = new ApiClient(
            new Client(['handler' => $stack]),
            UrlBuilder::create('https://project.firebaseio.com'),
            new DatabaseApiExceptionConverter(new ErrorResponseParser()),
        );
        $this->ref = new Reference(new Uri('https://project.firebaseio.com/items'), $apiClient);
    }

    public function testQueryModifiersBuildUriAndTransformValues(): void
    {
        $this->mock->append(new Response(200, [], '{"b":1,"a":2}'));

        $query = $this->ref
            ->orderByKey()
            ->startAt('a')
            ->startAfter('a')
            ->endAt('z')
            ->endBefore('z')
            ->equalTo('a')
            ->limitToFirst(5)
            ->limitToLast(2)
            ->shallow();

        $this->assertSame($this->ref, $query->getReference());
        parse_str($query->getUri()->getQuery(), $params);
        $this->assertSame([
            'orderBy' => '"$key"',
            'startAt' => '"a"',
            'startAfter' => '"a"',
            'endAt' => '"z"',
            'endBefore' => '"z"',
            'equalTo' => '"a"',
            'limitToFirst' => '5',
            'limitToLast' => '2',
            'shallow' => 'true',
        ], $params);
        $this->assertSame(['a' => 2, 'b' => 1], $query->getValue());
        $this->assertCount(1, $this->requests);
        $this->assertSame('/items', $this->requests[0]->getUri()->getPath());
        parse_str($this->requests[0]->getUri()->getQuery(), $sentParams);
        $this->assertSame($params, $sentParams);
    }

    public function testOnlyOneSorterIsAllowed(): void
    {
        $this->expectException(UnsupportedQuery::class);
        $this->expectExceptionMessage('already ordered');

        $this->ref->orderByKey()->orderByValue();
    }

    public function testApiErrorsAreConverted(): void
    {
        $this->mock->append(
            new Response(400, [], '{"error":"Index not defined"}'),
            new Response(503, [], '{"error":"Service Unavailable"}'),
            new Response(404, [], '{"error":"Not found"}'),
        );

        try {
            $this->ref->orderByValue()->getSnapshot();
            $this->fail('Expected UnsupportedQuery.');
        } catch (UnsupportedQuery $e) {
            $this->assertStringContainsString('Index not defined', $e->getMessage());
            $this->assertInstanceOf(DatabaseError::class, $e->getPrevious());
            $this->assertSame(400, $e->getPrevious()->getCode());
        }

        try {
            $this->ref->orderByValue()->getSnapshot();
            $this->fail('Expected UnsupportedQuery.');
        } catch (UnsupportedQuery $e) {
            $this->assertStringContainsString('Service Unavailable', $e->getMessage());
            $this->assertInstanceOf(DatabaseError::class, $e->getPrevious());
            $this->assertSame(503, $e->getPrevious()->getCode());
        }

        $this->expectException(DatabaseNotFound::class);
        $this->ref->orderByChild('key')->getSnapshot();
    }
}

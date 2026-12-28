<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Iterator;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\Query;
use Kreait\Firebase\Database\Reference;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\UnsupportedQuery;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function array_fill;
use function array_is_list;
use function array_keys;
use function parse_str;
use function range;
use function rawurlencode;
use function sprintf;

/**
 * @internal
 */
final class QueryTest extends TestCase
{
    private MockHandler $mock;

    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    private Reference $ref;

    private ApiClient $apiClient;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->requests = [];

        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->requests[] = $request;

            return $request;
        }));

        $this->apiClient = new ApiClient(
            new Client(['handler' => $stack]),
            UrlBuilder::create('https://project.firebaseio.com'),
            new DatabaseApiExceptionConverter(new ErrorResponseParser()),
        );
        $this->ref = new Reference(new Uri('https://project.firebaseio.com/items'), $this->apiClient);
    }

    public function testLimitingAQueryPreservesItsNamespaceAndOriginalUri(): void
    {
        $uri = new Uri('http://localhost:9000/items?ns=demo-project');
        $query = new Query(new Reference($uri, $this->apiClient), $this->apiClient);

        $limited = $query->limitToFirst(2);

        parse_str($limited->getUri()->getQuery(), $params);
        $this->assertSame('demo-project', $params['ns']);
        $this->assertSame('2', $params['limitToFirst']);
        $this->assertSame((string) $uri, (string) $query->getUri());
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

    public function testFilterEncodingForScalars(): void
    {
        $this->assertStringContainsString('startAt=1', (string) $this->ref->startAt(1));
        $this->assertStringContainsString('startAt=%22value%22', (string) $this->ref->startAt('value'));
        $this->assertStringContainsString('startAfter=1', (string) $this->ref->startAfter(1));
        $this->assertStringContainsString('startAfter=%22value%22', (string) $this->ref->startAfter('value'));
        $this->assertStringContainsString('endAt=1', (string) $this->ref->endAt(1));
        $this->assertStringContainsString('endAt=%22value%22', (string) $this->ref->endAt('value'));
        $this->assertStringContainsString('endBefore=1', (string) $this->ref->endBefore(1));
        $this->assertStringContainsString('endBefore=%22value%22', (string) $this->ref->endBefore('value'));
        $this->assertStringContainsString('equalTo=1', (string) $this->ref->equalTo(1));
        $this->assertStringContainsString('equalTo=%22value%22', (string) $this->ref->equalTo('value'));
        $this->assertStringContainsString('limitToFirst=1', (string) $this->ref->limitToFirst(1));
        $this->assertStringContainsString('limitToLast=1', (string) $this->ref->limitToLast(1));
        $this->assertStringContainsString('shallow=true', (string) $this->ref->shallow());
    }

    public function testLimitToFirstRejectsNonPositiveLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->ref->limitToFirst(0);
    }

    public function testLimitToLastRejectsNonPositiveLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->ref->limitToLast(0);
    }

    #[DataProvider('orderByChildProvider')]
    public function testOrderByChild(string $childKey, mixed $expected, mixed $given): void
    {
        $this->mock->append(new Response(200, [], Json::encode($given)));

        $query = $this->ref->orderByChild($childKey);

        $this->assertStringContainsString('orderBy='.rawurlencode(sprintf('"%s"', $childKey)), (string) $query);
        $this->assertSame($expected, $query->getValue());
    }

    /**
     * @return Iterator<array<int, mixed>>
     */
    public static function orderByChildProvider(): Iterator
    {
        yield 'scalar' => ['key', 'scalar', 'scalar'];
        yield 'array' => [
            'key',
            [
                'third' => ['key' => 1],
                'fourth' => ['key' => 2],
                'first' => ['key' => 3],
                'second' => ['key' => 4],
            ],
            [
                'first' => ['key' => 3],
                'second' => ['key' => 4],
                'third' => ['key' => 1],
                'fourth' => ['key' => 2],
            ],
        ];
        yield 'literal nested keys and stable ties' => [
            'first-name/0',
            ['c' => [], 'b' => ['first-name' => [1]], 'a' => ['first-name' => [1]], 'd' => ['first-name' => [2]]],
            ['d' => ['first-name' => [2]], 'b' => ['first-name' => [1]], 'a' => ['first-name' => [1]], 'c' => []],
        ];
        yield 'nested' => [
            'child/grandchild',
            [
                'third' => ['child' => ['grandchild' => 1]],
                'fourth' => ['child' => ['grandchild' => 2]],
                'first' => ['child' => ['grandchild' => 3]],
                'second' => ['child' => ['grandchild' => 4]],
            ],
            [
                'first' => ['child' => ['grandchild' => 3]],
                'second' => ['child' => ['grandchild' => 4]],
                'third' => ['child' => ['grandchild' => 1]],
                'fourth' => ['child' => ['grandchild' => 2]],
            ],
        ];
        yield 'super_nested' => [
            'child/grandchild/great_grandchild',
            [
                'third' => ['child' => ['grandchild' => ['great_grandchild' => 1]]],
                'fourth' => ['child' => ['grandchild' => ['great_grandchild' => 2]]],
                'first' => ['child' => ['grandchild' => ['great_grandchild' => 3]]],
                'second' => ['child' => ['grandchild' => ['great_grandchild' => 4]]],
            ],
            [
                'first' => ['child' => ['grandchild' => ['great_grandchild' => 3]]],
                'second' => ['child' => ['grandchild' => ['great_grandchild' => 4]]],
                'third' => ['child' => ['grandchild' => ['great_grandchild' => 1]]],
                'fourth' => ['child' => ['grandchild' => ['great_grandchild' => 2]]],
            ],
        ];
    }

    public function testOrderByKeyAndValueSortArraysAndPassThroughScalars(): void
    {
        $this->mock->append(
            new Response(200, [], '"scalar"'),
            new Response(200, [], '{"c":"any","a":"any","d":"any","b":"any"}'),
            new Response(200, [], '"scalar"'),
            new Response(200, [], '{"first":3,"second":4,"third":1,"fourth":2}'),
        );

        $this->assertStringContainsString('orderBy='.rawurlencode('"$key"'), (string) $this->ref->orderByKey());
        $this->assertSame('scalar', $this->ref->orderByKey()->getValue());
        $this->assertSame(['a' => 'any', 'b' => 'any', 'c' => 'any', 'd' => 'any'], $this->ref->orderByKey()->getValue());

        $this->assertStringContainsString('orderBy='.rawurlencode('"$value"'), (string) $this->ref->orderByValue());
        $this->assertSame('scalar', $this->ref->orderByValue()->getValue());
        $this->assertSame(['third' => 1, 'fourth' => 2, 'first' => 3, 'second' => 4], $this->ref->orderByValue()->getValue());
    }

    public function testOrderByValueFollowsFirebaseMixedTypeOrder(): void
    {
        $given = [
            'obj_z' => ['nested' => 2],
            'obj_a' => ['nested' => 1],
            'str_2' => '2',
            'str_10' => '10',
            'str_empty' => '',
            'num_pos' => 10,
            'num_float' => 1.5,
            'num_one' => 1,
            'num_zero' => 0,
            'num_neg' => -5,
            'bool_true' => true,
            'bool_false' => false,
            'null_val' => null,
        ];

        $this->mock->append(new Response(200, [], Json::encode($given)));

        $this->assertSame([
            'null_val' => null,
            'bool_false' => false,
            'bool_true' => true,
            'num_neg' => -5,
            'num_zero' => 0,
            'num_one' => 1,
            'num_float' => 1.5,
            'num_pos' => 10,
            'str_empty' => '',
            'str_10' => '10',
            'str_2' => '2',
            'obj_a' => ['nested' => 1],
            'obj_z' => ['nested' => 2],
        ], $this->ref->orderByValue()->getValue());
    }

    public function testOrderByChildFollowsFirebaseMixedTypeOrder(): void
    {
        $given = [
            'obj_z' => ['v' => ['a' => 1]],
            'obj_a' => ['v' => ['a' => 2]],
            'str_2' => ['v' => '2'],
            'str_10' => ['v' => '10'],
            'num_one' => ['v' => 1],
            'num_zero' => ['v' => 0],
            'num_neg' => ['v' => -1],
            'bool_true' => ['v' => true],
            'bool_false' => ['v' => false],
            'missing' => ['other' => 1],
        ];

        $this->mock->append(new Response(200, [], Json::encode($given)));

        $this->assertSame([
            'missing' => ['other' => 1],
            'bool_false' => ['v' => false],
            'bool_true' => ['v' => true],
            'num_neg' => ['v' => -1],
            'num_zero' => ['v' => 0],
            'num_one' => ['v' => 1],
            'str_10' => ['v' => '10'],
            'str_2' => ['v' => '2'],
            'obj_a' => ['v' => ['a' => 2]],
            'obj_z' => ['v' => ['a' => 1]],
        ], $this->ref->orderByChild('v')->getValue());
    }

    public function testObjectTiesPreserveListIndicesAndOrderInt32KeysBeforeStrings(): void
    {
        $elevenObjects = array_fill(0, 11, ['a' => 1]);
        $elevenChildObjects = array_fill(0, 11, ['v' => ['a' => 1]]);
        $mixedObjectKeys = [
            'z' => ['n' => 1],
            '2147483648' => ['n' => 2],
            '10' => ['n' => 3],
            '-2147483649' => ['n' => 4],
            '2' => ['n' => 5],
            '2147483647' => ['n' => 6],
            'a' => ['n' => 7],
            '-2147483648' => ['n' => 8],
        ];

        $this->mock->append(
            new Response(200, [], Json::encode($elevenObjects)),
            new Response(200, [], Json::encode($elevenChildObjects)),
            new Response(200, [], Json::encode($mixedObjectKeys)),
        );

        $byValue = $this->ref->orderByValue()->getValue();
        $this->assertIsArray($byValue);
        $this->assertTrue(array_is_list($byValue));
        $this->assertSame(range(0, 10), array_keys($byValue));

        $byChild = $this->ref->orderByChild('v')->getValue();
        $this->assertIsArray($byChild);
        $this->assertTrue(array_is_list($byChild));
        $this->assertSame(range(0, 10), array_keys($byChild));

        $sortedMixed = $this->ref->orderByValue()->getValue();
        $this->assertIsArray($sortedMixed);
        $this->assertSame(
            [-2147483648, 2, 10, 2147483647, -2147483649, 2147483648, 'a', 'z'],
            array_keys($sortedMixed),
        );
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

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Exception;

use Beste\Json;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\AppCheck\ApiConnectionFailed;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Tests\CreatesRequestExceptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class AppCheckApiExceptionConverterTest extends TestCase
{
    use CreatesRequestExceptions;

    private AppCheckApiExceptionConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new AppCheckApiExceptionConverter();
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItConvertsAConnectException(): void
    {
        $connectException = new ConnectException(
            'curl error xx',
            $this->createStub(RequestInterface::class),
        );

        $converted = $this->converter->convertException($connectException);

        $this->assertInstanceOf(ApiConnectionFailed::class, $converted);
        $this->assertNull($converted->getPrevious());
    }

    /**
     * @param class-string<object> $expectedClass
     */
    #[DataProvider('exceptions')]
    public function testItConvertsExceptions(Throwable $e, string $expectedClass): void
    {
        $converted = $this->converter->convertException($e);

        $this->assertInstanceOf($expectedClass, $converted);
        $this->assertNull($converted->getPrevious());
    }

    /**
     * @return Iterator<array<array<int, mixed>, mixed>>
     */
    public static function exceptions(): Iterator
    {
        yield 'connection error' => [new ConnectException('Connection Failed', new Request('GET', 'https://example.com')), ApiConnectionFailed::class];
        yield 'request error without response' => [self::createResponseLessRequestException('Request Failed', 0), AppCheckError::class];
        yield '401 without response' => [self::createResponseLessRequestException('Unauthenticated', 401), PermissionDenied::class];
        yield '403 without response' => [self::createResponseLessRequestException('Unauthorized', 403), PermissionDenied::class];
        yield '401' => [self::createRequestException(401, 'Unauthenticated'), PermissionDenied::class];
        yield '403' => [self::createRequestException(403, 'Unauthorized'), PermissionDenied::class];
        yield 'runtime error' => [new RuntimeException('Something else'), AppCheckError::class];
    }

    public static function createRequestException(int $code, string $identifier): RequestException
    {
        return self::createGuzzleRequestException(
            'Firebase Error Test',
            new Request('GET', 'https://example.com'),
            new Response($code, [], Json::encode([
                'error' => [
                    'errors' => [
                        'domain' => 'global',
                        'reason' => 'invalid',
                        'message' => $identifier,
                    ],
                    'code' => $code,
                    'message' => 'Some error that might include the identifier "'.$identifier.'"',
                ],
            ])),
        );
    }

    private static function createResponseLessRequestException(string $message, int $code): RequestException
    {
        return new class($message, new Request('POST', 'https://example.com', [], '{"app_check_token":"secret-token"}'), $code) extends RequestException {
            public function __construct(string $message, RequestInterface $request, int $code)
            {
                parent::__construct($message, $request);
                $this->code = $code;
            }
        };
    }
}

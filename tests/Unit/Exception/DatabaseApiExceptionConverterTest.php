<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Exception;

use Beste\Json;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Exception\Database\ApiConnectionFailed;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\PermissionDenied;
use Kreait\Firebase\Exception\Database\PreconditionFailed;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\Tests\CreatesRequestExceptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

use function ini_get;
use function ini_set;
use function print_r;

/**
 * @internal
 */
final class DatabaseApiExceptionConverterTest extends TestCase
{
    use CreatesRequestExceptions;

    private DatabaseApiExceptionConverter $converter;

    private Request $request;

    protected function setUp(): void
    {
        $this->converter = new DatabaseApiExceptionConverter(new ErrorResponseParser());
        $this->request = new Request('GET', 'https://my-project.firebaseio.com');
    }

    public function testItConvertsARequestExceptionThatDoesNotIncludeValidJson(): void
    {
        $requestException = self::createGuzzleRequestException(
            'Error without valid json',
            $this->request,
            new Response(400, [], $responseBody = '{"what is this"'),
        );

        $convertedError = $this->converter->convertException($requestException);

        $this->assertInstanceOf(DatabaseError::class, $convertedError);
        $this->assertSame($responseBody, $convertedError->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItConvertsAConnectException(): void
    {
        $connectException = new ConnectException(
            'curl error xx',
            $this->request,
        );

        $this->assertInstanceOf(ApiConnectionFailed::class, $this->converter->convertException($connectException));
    }

    /**
     * @see https://github.com/beste/firebase-php/issues/295
     */
    public function testItHandlesAnExtendedErrorFormatInAResponse(): void
    {
        // see https://firebase.google.com/docs/reference/rest/auth/#section-error-response
        $e = new ClientException(
            'Unused',
            $this->request,
            new Response(400, [], '{"error": {"message": "Foo"}}'),
        );

        $result = $this->converter->convertException($e);

        $this->assertStringContainsString('Foo', $result->getMessage());
        $this->assertSame($e, $result->getPrevious());
    }

    public function testItConvertsA401ResponseToAPermissionDeniedError(): void
    {
        $e = new ClientException(
            'Foo',
            $this->request,
            new Response(401, [], Json::encode(['error' => 'Permission denied'])),
        );

        $result = $this->converter->convertException($e);

        $this->assertInstanceOf(PermissionDenied::class, $result);
    }

    public function testItConvertsA403ResponseToAPermissionDeniedError(): void
    {
        $e = new ClientException(
            'Foo',
            $this->request,
            new Response(403, [], Json::encode(['error' => 'Permission denied'])),
        );

        $result = $this->converter->convertException($e);

        $this->assertInstanceOf(PermissionDenied::class, $result);
    }

    public function testItConvertsA404ResponseToADatabaseNotFoundError(): void
    {
        $e = new ClientException(
            'Foo',
            $this->request,
            new Response(404, [], Json::encode(['error' => 'Not found'])),
        );

        $result = $this->converter->convertException($e);

        $this->assertInstanceOf(DatabaseNotFound::class, $result);
    }

    public function testItUsesTheResponseBodyAsMessageWhenNoJsonIsPresent(): void
    {
        $e = new ClientException(
            'Foo',
            $this->request,
            new Response(500, [], $body = '<html lang="en"><body>Some server exception</body></html>'),
        );
        $result = $this->converter->convertException($e);

        $this->assertSame($body, $result->getMessage());
    }

    public function testItConvertsA412ResponseWithoutExposingItsBody(): void
    {
        $sentinel = 'secret-db-value-sentinel';
        $e = new ClientException(
            'Precondition Failed: '.$sentinel,
            $this->request,
            new Response(412, [], '{"secret":"'.$sentinel.'"}'),
        );

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $result = $this->converter->convertException($e);

            $this->assertInstanceOf(PreconditionFailed::class, $result);
            $this->assertSame('Precondition failed', $result->getMessage());
            $this->assertStringNotContainsString($sentinel, $result->getMessage());
            $this->assertNull($result->getPrevious());
            $this->assertStringNotContainsString($sentinel, print_r($result->getTrace(), true));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }
}

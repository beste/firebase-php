<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Exception;

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\RemoteConfig\ApiConnectionFailed;
use Kreait\Firebase\Exception\RemoteConfig\OperationAborted;
use Kreait\Firebase\Exception\RemoteConfig\PermissionDenied;
use Kreait\Firebase\Exception\RemoteConfig\RemoteConfigError;
use Kreait\Firebase\Exception\RemoteConfig\ValidationFailed;
use Kreait\Firebase\Exception\RemoteConfig\VersionMismatch;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
final class RemoteConfigApiExceptionConverterTest extends TestCase
{
    private RemoteConfigApiExceptionConverter $converter;

    private Request $request;

    protected function setUp(): void
    {
        $this->converter = new RemoteConfigApiExceptionConverter();
        $this->request = new Request('GET', 'https://firebaseremoteconfig.googleapis.com');
    }

    /**
     * @param class-string $expectedClass
     */
    #[DataProvider('apiErrorResponses')]
    public function testConvertsApiErrors(int $status, string $body, string $expectedClass): void
    {
        $exception = new ClientException('err', $this->request, new Response($status, [], $body));

        $this->assertInstanceOf($expectedClass, $this->converter->convertException($exception));
    }

    /**
     * @return Iterator<string, array{int, string, class-string}>
     */
    public static function apiErrorResponses(): Iterator
    {
        yield 'permission denied' => [403, '{"error":{"message":"PERMISSION_DENIED"}}', PermissionDenied::class];
        yield 'permission denied via status' => [403, '{"error":{"status":"PERMISSION_DENIED"}}', PermissionDenied::class];
        yield 'permission denied via status with message' => [403, '{"error":{"status":"PERMISSION_DENIED","message":"Caller lacks permission"}}', PermissionDenied::class];
        yield 'aborted' => [409, '{"error":{"message":"ABORTED"}}', OperationAborted::class];
        yield 'version mismatch' => [412, '{"error":{"message":"VERSION_MISMATCH"}}', VersionMismatch::class];
        yield 'version mismatch via string error' => [412, '{"error":"VERSION_MISMATCH"}', VersionMismatch::class];
        yield 'validation error' => [400, '{"error":{"message":"VALIDATION_ERROR"}}', ValidationFailed::class];
        yield 'generic error' => [500, '{"error":{"message":"INTERNAL"}}', RemoteConfigError::class];
    }

    public function testSanitizesUnrecognizedErrorBodies(): void
    {
        foreach ([
            [400, '{"error":"SECRET_MARKER"}'],
            [400, '{"raw":"SECRET_MARKER"}'],
            [500, '<html>SECRET_MARKER</html>'],
        ] as [$status, $body]) {
            $converted = $this->converter->convertResponse(new Response($status, [], $body));

            $this->assertInstanceOf(RemoteConfigError::class, $converted);
            $this->assertSame("The Remote Config API returned an error response (HTTP {$status}).", $converted->getMessage());
            $this->assertStringNotContainsString('SECRET_MARKER', $converted->getMessage());
        }

        $converted = $this->converter->convertResponse(new Response(403, [], '{"error":{"status":"PERMISSION_DENIED","message":"Caller lacks permission"}}'));
        $this->assertInstanceOf(PermissionDenied::class, $converted);
        $this->assertSame('Caller lacks permission', $converted->getMessage());
    }

    public function testConvertsNetworkAndGenericThrowables(): void
    {
        $this->assertInstanceOf(
            ApiConnectionFailed::class,
            $this->converter->convertException(new ConnectException('offline', $this->request)),
        );
        $this->assertInstanceOf(
            RemoteConfigError::class,
            $this->converter->convertException(new RuntimeException('boom')),
        );
    }
}

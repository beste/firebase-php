<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Exception\RemoteConfig\ApiConnectionFailed;
use Kreait\Firebase\Exception\RemoteConfig\OperationAborted;
use Kreait\Firebase\Exception\RemoteConfig\PermissionDenied;
use Kreait\Firebase\Exception\RemoteConfig\RemoteConfigError;
use Kreait\Firebase\Exception\RemoteConfig\ValidationFailed;
use Kreait\Firebase\Exception\RemoteConfig\VersionMismatch;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function stripos;

/**
 * @internal
 */
final readonly class RemoteConfigApiExceptionConverter
{
    /**
     * @var array<non-empty-string, class-string<RemoteConfigException>>
     */
    private const array ERROR_MAP = [
        'permission_denied' => PermissionDenied::class,
        'aborted' => OperationAborted::class,
        'version_mismatch' => VersionMismatch::class,
        'validation_error' => ValidationFailed::class,
    ];

    public function __construct(private ErrorResponseParser $responseParser)
    {
    }

    public function convertException(Throwable $exception): RemoteConfigException
    {
        if ($exception instanceof RequestException) {
            return $this->convertGuzzleRequestException($exception);
        }

        if ($exception instanceof NetworkExceptionInterface) {
            return new ApiConnectionFailed(
                message: 'Unable to connect to the API: '.$exception->getMessage(),
                previous: $exception
            );
        }

        return new RemoteConfigError(message: $exception->getMessage(), previous: $exception);
    }

    private function convertGuzzleRequestException(RequestException $e): RemoteConfigException
    {
        $message = $e->getMessage();
        $code = $e->getCode();
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            $message = $this->responseParser->getErrorReasonFromResponse($response);
            $code = $response->getStatusCode();
        }

        foreach (self::ERROR_MAP as $needle => $exceptionClass) {
            if (stripos($message, $needle) !== false) {
                return new $exceptionClass($message, $code, $e);
            }
        }

        return new RemoteConfigError($message, $code, $e);
    }
}

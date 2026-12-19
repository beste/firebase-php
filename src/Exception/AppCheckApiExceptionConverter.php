<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

use Fig\Http\Message\StatusCodeInterface as StatusCode;
use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Exception\AppCheck\ApiConnectionFailed;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;

/**
 * @internal
 */
final readonly class AppCheckApiExceptionConverter
{
    public function __construct(private ErrorResponseParser $responseParser)
    {
    }

    public function convertException(#[SensitiveParameter] Throwable $exception): AppCheckException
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

        return new AppCheckError(message: $exception->getMessage(), previous: $exception);
    }

    public function convertResponse(#[SensitiveParameter] ResponseInterface $response): AppCheckException
    {
        $code = $response->getStatusCode();
        $fallback = match ($code) {
            StatusCode::STATUS_UNAUTHORIZED, StatusCode::STATUS_FORBIDDEN => 'Permission denied.',
            default => "The App Check API returned an error response (HTTP {$code}).",
        };
        $message = ErrorResponseParser::extractErrorMessage($response, $fallback);

        return match ($code) {
            StatusCode::STATUS_UNAUTHORIZED, StatusCode::STATUS_FORBIDDEN => new PermissionDenied($message, $code),
            default => new AppCheckError($message, $code),
        };
    }

    private function convertGuzzleRequestException(#[SensitiveParameter] RequestException $e): AppCheckException
    {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            return $this->convertResponse($response);
        }

        [$message, $code] = $this->responseParser->parseRequestException($e);

        return match ($code) {
            StatusCode::STATUS_UNAUTHORIZED, StatusCode::STATUS_FORBIDDEN => new PermissionDenied($message, $code, $e),
            default => new AppCheckError($message, $code, $e),
        };
    }
}

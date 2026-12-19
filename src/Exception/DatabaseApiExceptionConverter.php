<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

use Fig\Http\Message\StatusCodeInterface as StatusCode;
use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Exception\Database\ApiConnectionFailed;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\PermissionDenied;
use Kreait\Firebase\Exception\Database\PreconditionFailed;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use Throwable;

/**
 * @internal
 */
final readonly class DatabaseApiExceptionConverter
{
    public function __construct(private ErrorResponseParser $responseParser)
    {
    }

    public function convertException(#[SensitiveParameter] Throwable $exception): DatabaseException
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

        return new DatabaseError(message: $exception->getMessage(), previous: $exception);
    }

    public function convertResponse(#[SensitiveParameter] ResponseInterface $response, #[SensitiveParameter] ?Throwable $previous = null, ?UriInterface $requestUri = null): DatabaseException
    {
        $code = $response->getStatusCode();

        if ($code === StatusCode::STATUS_PRECONDITION_FAILED) {
            return new PreconditionFailed('Precondition failed', $code);
        }

        if ($code < StatusCode::STATUS_BAD_REQUEST) {
            return new DatabaseError("Unexpected HTTP response status {$code}.", $code);
        }

        $message = $this->responseParser->getErrorReasonFromResponse($response);

        return match ($code) {
            StatusCode::STATUS_UNAUTHORIZED, StatusCode::STATUS_FORBIDDEN => new PermissionDenied($message, $code, $previous),
            StatusCode::STATUS_NOT_FOUND => $requestUri instanceof UriInterface
                ? DatabaseNotFound::fromUri($requestUri)
                : new DatabaseError($message, $code, $previous),
            default => new DatabaseError($message, $code, $previous),
        };
    }

    private function convertGuzzleRequestException(#[SensitiveParameter] RequestException $e): DatabaseException
    {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            return $this->convertResponse($response, $e, $e->getRequest()->getUri());
        }

        return new DatabaseError($e->getMessage(), $e->getCode(), $e);
    }
}

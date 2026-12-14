<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

use Beste\Clock\SystemClock;
use DateInterval;
use DateTimeImmutable;
use Fig\Http\Message\StatusCodeInterface as StatusCode;
use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function is_array;
use function is_numeric;
use function str_contains;
use function strtolower;

/**
 * @internal
 */
final readonly class MessagingApiExceptionConverter
{
    private ErrorResponseParser $responseParser;

    private ClockInterface $clock;

    public function __construct(?ClockInterface $clock = null)
    {
        $this->responseParser = new ErrorResponseParser();
        $this->clock = $clock ?? SystemClock::create();
    }

    public function convertException(Throwable $exception): MessagingException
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

        return new MessagingError(message: $exception->getMessage(), previous: $exception);
    }

    public function convertResponse(ResponseInterface $response, ?Throwable $previous = null): MessagingException
    {
        $code = $response->getStatusCode();

        if ($code < StatusCode::STATUS_BAD_REQUEST) {
            throw new InvalidArgumentException('Cannot convert a non-failed response to an exception');
        }

        [$message, $errors] = $this->responseParser->parseResponse($response);

        if ($code === StatusCode::STATUS_BAD_GATEWAY && !str_contains(strtolower($response->getHeaderLine('Content-Type')), 'json')) {
            // Adding 30 seconds as a fallback retry after because the HTML response suggests it
            // See https://github.com/beste/firebase-php/issues/988
            $retryAfter = $this->getRetryAfter($response) ?? $this->clock->now()->add(new DateInterval('PT30S'));

            return (new ServerUnavailable('The server encountered a temporary error and could not complete your request.', previous: $previous))
                ->withErrors($errors)
                ->withRetryAfter($retryAfter);
        }

        $convertedError = match ($code) {
            StatusCode::STATUS_BAD_REQUEST => new InvalidMessage($message, previous: $previous),
            StatusCode::STATUS_UNAUTHORIZED => new AuthenticationError($message, previous: $previous),
            StatusCode::STATUS_FORBIDDEN => $this->isSenderIdMismatch($errors, $message)
                ? new SenderIdMismatch($message, previous: $previous)
                : new AuthenticationError($message, previous: $previous),
            StatusCode::STATUS_NOT_FOUND => new NotFound($message, previous: $previous),
            StatusCode::STATUS_TOO_MANY_REQUESTS => new QuotaExceeded($message, previous: $previous),
            StatusCode::STATUS_INTERNAL_SERVER_ERROR => new ServerError($message, previous: $previous),
            StatusCode::STATUS_BAD_GATEWAY, StatusCode::STATUS_SERVICE_UNAVAILABLE => new ServerUnavailable($message, previous: $previous),
            default => new MessagingError($message, $code, $previous),
        };

        $convertedError = $convertedError->withErrors($errors);

        if ($convertedError instanceof QuotaExceeded || $convertedError instanceof ServerUnavailable) {
            $retryAfter = $this->getRetryAfter($response);

            if ($retryAfter instanceof DateTimeImmutable) {
                $convertedError = $convertedError->withRetryAfter($retryAfter);
            }
        }

        return $convertedError;
    }

    private function convertGuzzleRequestException(RequestException $e): MessagingException
    {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            return $this->convertResponse($response, $e);
        }

        return new MessagingError(message: $e->getMessage(), previous: $e);
    }

    /**
     * @see https://firebase.google.com/docs/reference/fcm/rest/v1/ErrorCode
     *
     * @param array<mixed> $errors
     */
    private function isSenderIdMismatch(array $errors, string $message): bool
    {
        $details = $errors['error']['details'] ?? [];

        if (is_array($details)) {
            foreach ($details as $detail) {
                if (is_array($detail) && ($detail['errorCode'] ?? null) === 'SENDER_ID_MISMATCH') {
                    return true;
                }
            }
        }

        return strtolower($message) === 'senderid mismatch';
    }

    private function getRetryAfter(ResponseInterface $response): ?DateTimeImmutable
    {
        $retryAfter = $response->getHeaderLine('Retry-After');

        if ($retryAfter === '') {
            return null;
        }

        if (is_numeric($retryAfter)) {
            return $this->clock->now()->modify("+{$retryAfter} seconds");
        }

        try {
            return new DateTimeImmutable($retryAfter);
        } catch (Throwable) {
            return null;
        }
    }
}

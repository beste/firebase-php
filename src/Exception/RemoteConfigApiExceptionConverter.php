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
use Kreait\Firebase\Util;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;
use UnexpectedValueException;

use function is_array;
use function is_string;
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

    public function convertException(#[SensitiveParameter] Throwable $exception): RemoteConfigException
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

    public function convertResponse(#[SensitiveParameter] ResponseInterface $response): RemoteConfigException
    {
        $code = $response->getStatusCode();
        $fallback = "The Remote Config API returned an error response (HTTP {$code}).";

        try {
            $decoded = Util::decodeJson((string) $response->getBody(), true);
        } catch (UnexpectedValueException) {
            return new RemoteConfigError($fallback, $code);
        }

        $error = is_array($decoded) ? ($decoded['error'] ?? null) : null;
        $message = is_array($error) && is_string($error['message'] ?? null) && $error['message'] !== ''
            ? $error['message']
            : $fallback;

        $exceptionClass = $this->resolveExceptionClass($message);

        if ($exceptionClass === RemoteConfigError::class) {
            $identifier = match (true) {
                is_array($error) && is_string($error['status'] ?? null) => $error['status'],
                is_string($error) => $error,
                default => null,
            };

            if ($identifier !== null) {
                $exceptionClass = $this->resolveExceptionClass($identifier);
            }
        }

        return new $exceptionClass($message, $code);
    }

    private function convertGuzzleRequestException(#[SensitiveParameter] RequestException $e): RemoteConfigException
    {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            return $this->convertResponse($response);
        }

        $message = $e->getMessage();
        $exceptionClass = $this->resolveExceptionClass($message);

        return new $exceptionClass($message, $e->getCode(), $e);
    }

    /**
     * @return class-string<RemoteConfigException>
     */
    private function resolveExceptionClass(#[SensitiveParameter] string $value): string
    {
        foreach (self::ERROR_MAP as $needle => $exceptionClass) {
            if (stripos($value, $needle) !== false) {
                return $exceptionClass;
            }
        }

        return RemoteConfigError::class;
    }
}

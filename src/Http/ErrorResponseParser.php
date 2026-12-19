<?php

declare(strict_types=1);

namespace Kreait\Firebase\Http;

use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Util;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use UnexpectedValueException;

use function is_array;
use function is_string;

/**
 * @internal
 */
final class ErrorResponseParser
{
    /** @return array{string, int} */
    public function parseRequestException(RequestException $exception): array
    {
        $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            return [$this->getErrorReasonFromResponse($response), $response->getStatusCode()];
        }

        return [$exception->getMessage(), $exception->getCode()];
    }

    public function getErrorReasonFromResponse(#[SensitiveParameter] ResponseInterface $response): string
    {
        return $this->parseResponse($response)[0];
    }

    /**
     * @return array{0: string, 1: array<mixed>}
     */
    public function parseResponse(#[SensitiveParameter] ResponseInterface $response): array
    {
        $responseBody = (string) $response->getBody();

        try {
            $data = Util::decodeJson($responseBody, true);
        } catch (UnexpectedValueException) {
            return [$responseBody, []];
        }

        if (!is_array($data)) {
            return [$responseBody, []];
        }

        $error = $data['error'] ?? null;
        $reason = match (true) {
            is_array($error) && is_string($error['message'] ?? null) => $error['message'],
            is_string($error) => $error,
            default => $responseBody,
        };

        return [$reason, $data];
    }

    public static function extractErrorMessage(#[SensitiveParameter] ResponseInterface $response, string $fallbackMessage): string
    {
        try {
            $decoded = Util::decodeJson((string) $response->getBody(), true);
        } catch (UnexpectedValueException) {
            return $fallbackMessage;
        }

        if (!is_array($decoded)) {
            return $fallbackMessage;
        }

        $error = $decoded['error'] ?? null;
        $message = is_array($error) ? ($error['message'] ?? null) : null;

        return is_string($message) && $message !== '' ? $message : $fallbackMessage;
    }
}

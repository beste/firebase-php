<?php

declare(strict_types=1);

namespace Kreait\Firebase\Http;

use Beste\Json;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use UnexpectedValueException;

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

    public function getErrorReasonFromResponse(ResponseInterface $response): string
    {
        return $this->parseResponse($response)[0];
    }

    /**
     * @return array{0: string, 1: array<mixed>}
     */
    public function parseResponse(ResponseInterface $response): array
    {
        $responseBody = (string) $response->getBody();

        try {
            $decoded = Json::decode($responseBody, false);
        } catch (UnexpectedValueException) {
            return [$responseBody, []];
        }

        if (!($decoded instanceof stdClass)) {
            return [$responseBody, []];
        }

        $data = Json::decode($responseBody, true);

        $reason = match (true) {
            is_string($data['error']['message'] ?? null) => $data['error']['message'],
            is_string($data['error'] ?? null) => $data['error'],
            default => $responseBody,
        };

        return [$reason, $data];
    }

    public static function extractErrorMessage(ResponseInterface $response, string $fallbackMessage): string
    {
        try {
            $decoded = Json::decode((string) $response->getBody(), false);
        } catch (UnexpectedValueException) {
            return $fallbackMessage;
        }

        if (!($decoded instanceof stdClass)) {
            return $fallbackMessage;
        }

        $error = $decoded->error ?? null;
        $message = $error instanceof stdClass ? ($error->message ?? null) : null;

        return is_string($message) && $message !== '' ? $message : $fallbackMessage;
    }
}

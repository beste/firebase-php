<?php

declare(strict_types=1);

namespace Kreait\Firebase\Http;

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
    /**
     * @return array{reason: string, data: array<mixed>}
     */
    public function parseResponse(#[SensitiveParameter] ResponseInterface $response): array
    {
        $responseBody = (string) $response->getBody();

        try {
            $data = Util::decodeJson($responseBody, true);
        } catch (UnexpectedValueException) {
            return ['reason' => $responseBody, 'data' => []];
        }

        if (!is_array($data)) {
            return ['reason' => $responseBody, 'data' => []];
        }

        $error = $data['error'] ?? null;
        $reason = match (true) {
            is_array($error) && is_string($error['message'] ?? null) => $error['message'],
            is_string($error) => $error,
            default => $responseBody,
        };

        return ['reason' => $reason, 'data' => $data];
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

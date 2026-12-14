<?php

declare(strict_types=1);

namespace Kreait\Firebase\Http;

use Beste\Json;
use Psr\Http\Message\ResponseInterface;
use UnexpectedValueException;

use function is_string;

/**
 * @internal
 */
final class ErrorResponseParser
{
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
            $data = Json::decode($responseBody, true);
        } catch (UnexpectedValueException) {
            return [$responseBody, []];
        }

        $reason = match (true) {
            is_string($data['error']['message'] ?? null) => $data['error']['message'],
            is_string($data['error'] ?? null) => $data['error'],
            default => $responseBody,
        };

        return [$reason, $data];
    }
}

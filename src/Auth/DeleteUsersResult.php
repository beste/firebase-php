<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use Beste\Json;
use Kreait\Firebase\Exception\Auth\AuthError;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use UnexpectedValueException;

use function array_key_exists;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function property_exists;

final readonly class DeleteUsersResult
{
    /**
     * @param list<array{
     *     index: int,
     *     localId: string,
     *     message: string
     * }> $rawErrors
     */
    private function __construct(
        private int $successCount,
        private int $failureCount,
        private array $rawErrors,
    ) {
    }

    /**
     * @internal
     */
    public static function fromRequestAndResponse(DeleteUsersRequest $request, ResponseInterface $response): self
    {
        try {
            $decoded = Json::decode((string) $response->getBody(), false);
        } catch (UnexpectedValueException $e) {
            throw new AuthError('Unable to parse the response data: '.$e->getMessage(), previous: $e);
        }

        if (!($decoded instanceof stdClass)) {
            throw new AuthError('Unable to parse the response data: expected a JSON object');
        }

        $uids = $request->uids();
        $uidCount = count($uids);
        $rawErrors = [];
        $seenIndices = [];

        if (property_exists($decoded, 'errors')) {
            if (!is_array($decoded->errors)) {
                throw new AuthError('Expected API response field "errors" to be a list.');
            }

            if (count($decoded->errors) > $uidCount) {
                throw new AuthError('The API returned more deletion errors than requested users.');
            }

            foreach ($decoded->errors as $entry) {
                if (!($entry instanceof stdClass)) {
                    throw new AuthError('Expected each deletion error entry to be a JSON object.');
                }

                $index = $entry->index ?? null;
                $localId = $entry->localId ?? null;
                $message = $entry->message ?? null;

                if (
                    !is_int($index)
                    || !array_key_exists($index, $uids)
                    || isset($seenIndices[$index])
                    || !is_string($localId)
                    || $localId !== $uids[$index]
                    || !is_string($message)
                ) {
                    throw new AuthError('The API returned a malformed deletion error entry.');
                }

                $seenIndices[$index] = true;
                $rawErrors[] = [
                    'index' => $index,
                    'localId' => $localId,
                    'message' => $message,
                ];
            }
        }

        $failureCount = count($rawErrors);
        $successCount = $uidCount - $failureCount;

        return new self($successCount, $failureCount, $rawErrors);
    }

    public function failureCount(): int
    {
        return $this->failureCount;
    }

    public function successCount(): int
    {
        return $this->successCount;
    }

    /**
     * @return list<array{
     *     index: int,
     *     localId: string,
     *     message: string
     * }>
     */
    public function rawErrors(): array
    {
        return $this->rawErrors;
    }
}

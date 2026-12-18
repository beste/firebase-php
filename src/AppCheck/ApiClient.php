<?php

declare(strict_types=1);

namespace Kreait\Firebase\AppCheck;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Kreait\Firebase\Exception\AppCheck\AppCheckError;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Exception\AppCheckException;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_key_exists;
use function is_array;
use function is_bool;
use function property_exists;

/**
 * @internal
 *
 * @phpstan-import-type AppCheckTokenShape from AppCheckToken
 * @phpstan-import-type DebugTokenShape from DebugToken
 */
final readonly class ApiClient
{
    public function __construct(
        private ClientInterface $client,
        private AppCheckApiExceptionConverter $errorHandler,
    ) {
    }

    /**
     * @throws AppCheckException
     *
     * @return AppCheckTokenShape
     */
    public function exchangeCustomToken(string $appId, #[SensitiveParameter] string $customToken): array
    {
        /** @var AppCheckTokenShape */
        return $this->requestJson('POST', 'apps/'.$appId.':exchangeCustomToken', ['customToken' => $customToken]);
    }

    /**
     * @throws AppCheckException
     *
     * @return DebugTokenShape
     */
    public function createDebugToken(string $appId, string $displayName, #[SensitiveParameter] string $token): array
    {
        /** @var DebugTokenShape */
        return $this->requestJson('POST', 'apps/'.$appId.'/debugTokens', [
            'displayName' => $displayName,
            'token' => $token,
        ]);
    }

    /**
     * @throws AppCheckException
     *
     * @return DebugTokenShape
     */
    public function getDebugToken(string $appId, string $debugTokenId): array
    {
        /** @var DebugTokenShape */
        return $this->requestJson('GET', 'apps/'.$appId.'/debugTokens/'.$debugTokenId);
    }

    /**
     * @throws AppCheckException
     *
     * @return array<mixed>
     */
    public function listDebugTokens(string $appId, ?string $pageToken = null): array
    {
        $query = $pageToken !== null && $pageToken !== '' ? ['pageToken' => $pageToken] : [];

        return $this->requestJson('GET', 'apps/'.$appId.'/debugTokens', query: $query, listField: 'debugTokens');
    }

    /**
     * @throws AppCheckException
     *
     * @return DebugTokenShape
     */
    public function updateDebugToken(string $appId, string $debugTokenId, string $displayName): array
    {
        /** @var DebugTokenShape */
        return $this->requestJson(
            'PATCH',
            'apps/'.$appId.'/debugTokens/'.$debugTokenId,
            body: ['displayName' => $displayName],
            query: ['updateMask' => 'displayName'],
        );
    }

    /**
     * @throws AppCheckException
     */
    public function deleteDebugToken(string $appId, string $debugTokenId): void
    {
        $this->request('DELETE', 'apps/'.$appId.'/debugTokens/'.$debugTokenId);
    }

    /**
     * @param non-empty-string $projectId
     *
     * @throws AppCheckException
     */
    public function verifyReplayProtection(#[SensitiveParameter] string $token, string $projectId): bool
    {
        /** @var array{alreadyConsumed?: mixed} $decoded */
        $decoded = $this->requestJson(
            'POST',
            'https://firebaseappcheck.googleapis.com/v1beta/projects/'.$projectId.':verifyAppCheckToken',
            ['app_check_token' => $token],
        );

        if (!array_key_exists('alreadyConsumed', $decoded)) {
            return false;
        }

        if (!is_bool($decoded['alreadyConsumed'])) {
            throw new AppCheckError('The App Check API returned an invalid "alreadyConsumed" value.');
        }

        return $decoded['alreadyConsumed'];
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $path
     * @param array<string, mixed>|null $body
     * @param array<string, string> $query
     * @param non-empty-string|null $listField
     *
     * @throws AppCheckException
     *
     * @return array<mixed>
     */
    private function requestJson(string $method, string $path, #[SensitiveParameter] ?array $body = null, array $query = [], ?string $listField = null): array
    {
        $options = [];

        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($body !== null) {
            $options['headers'] = ['Content-Type' => 'application/json; UTF-8'];
            $options['body'] = Json::encode($body);
        }

        $response = $this->request($method, $path, $options);
        $body = (string) $response->getBody();

        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw new AppCheckError('Unable to parse the response data: '.$e->getMessage(), previous: $e);
        }

        if (!($decoded instanceof stdClass)) {
            throw new AppCheckError('Unable to parse the response data: expected a JSON object');
        }

        if ($listField !== null && property_exists($decoded, $listField) && !is_array($decoded->{$listField})) {
            throw new AppCheckError("Expected API response field \"{$listField}\" to be a list.");
        }

        return Json::decode($body, true);
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $path
     * @param array<string, mixed> $options
     *
     * @throws AppCheckException
     */
    private function request(string $method, string $path, #[SensitiveParameter] array $options = []): ResponseInterface
    {
        $options['http_errors'] = true;

        try {
            $response = $this->client->request($method, $path, $options);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        if ($response->getStatusCode() >= 400) {
            throw $this->errorHandler->convertException(RequestException::create(new Request($method, $path), $response));
        }

        return $response;
    }
}

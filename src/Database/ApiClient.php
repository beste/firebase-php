<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Exception\DatabaseException;
use Kreait\Firebase\Util;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;
use UnexpectedValueException;

use function is_array;
use function is_string;
use function ltrim;

/**
 * @internal
 */
final readonly class ApiClient
{
    public function __construct(
        private ClientInterface $client,
        private UrlBuilder $resourceUrlBuilder,
        private DatabaseApiExceptionConverter $errorHandler,
    ) {
    }

    /**
     * @throws DatabaseException
     */
    public function get(string $path): mixed
    {
        $response = $this->requestApi('GET', $path);

        return $this->decodeResponse($response);
    }

    /**
     * @throws DatabaseException
     *
     * @return array<string, mixed>
     */
    public function getWithETag(string $path): array
    {
        $response = $this->requestApi('GET', $path, [
            'headers' => ['X-Firebase-ETag' => 'true'],
        ]);

        $etag = $response->getHeaderLine('ETag');

        if ($etag === '') {
            throw new DatabaseError('The database response did not include an ETag header.');
        }

        return [
            'value' => $this->decodeResponse($response),
            'etag' => $etag,
        ];
    }

    /**
     * @throws DatabaseException
     */
    public function set(string $path, mixed $value): mixed
    {
        $response = $this->requestApi('PUT', $path, ['json' => $value]);

        return $this->decodeResponse($response);
    }

    /**
     * @throws DatabaseException
     */
    public function setWithEtag(string $path, mixed $value, string $etag): ?string
    {
        $response = $this->requestApi('PUT', $path, [
            'headers' => [
                'if-match' => $etag,
                'X-Firebase-ETag' => 'true',
            ],
            'json' => $value,
        ]);

        $newEtag = $response->getHeaderLine('ETag');

        return $newEtag !== '' ? $newEtag : null;
    }

    /**
     * @throws DatabaseException
     */
    public function removeWithEtag(string $path, string $etag): ?string
    {
        $response = $this->requestApi('DELETE', $path, [
            'headers' => [
                'if-match' => $etag,
                'X-Firebase-ETag' => 'true',
            ],
        ]);

        $newEtag = $response->getHeaderLine('ETag');

        return $newEtag !== '' ? $newEtag : null;
    }

    /**
     * @throws DatabaseException
     */
    public function updateRules(string $path, RuleSet $ruleSet): mixed
    {
        $rules = $ruleSet->getRules();
        $encodedRules = Json::encode(Util::jsonObject($rules));

        $response = $this->requestApi('PUT', $path, [
            'body' => $encodedRules,
        ]);

        return $this->decodeResponse($response);
    }

    /**
     * @throws DatabaseException
     */
    public function push(string $path, mixed $value): string
    {
        $response = $this->requestApi('POST', $path, ['json' => $value]);
        $data = $this->decodeResponse($response);
        $name = is_array($data) ? ($data['name'] ?? null) : null;

        if (!is_string($name) || $name === '') {
            throw new DatabaseError('Expected API response to contain a non-empty string "name".');
        }

        return $name;
    }

    /**
     * @throws DatabaseException
     */
    public function remove(string $path): void
    {
        $this->requestApi('DELETE', $path);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @throws DatabaseException
     */
    public function update(string $path, array $values): void
    {
        $this->requestApi('PATCH', $path, ['json' => $values]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws DatabaseException
     */
    private function requestApi(string $method, string $path, array $options = []): ResponseInterface
    {
        $uri = new Uri('/'.ltrim($path, '/'));

        $url = $this->resourceUrlBuilder->getUrl(
            $uri->getPath(),
            Query::parse($uri->getQuery()),
        );

        $request = new Request($method, $url);
        $options['http_errors'] = false;

        if ($method !== 'GET') {
            $options['allow_redirects'] = false;
        }

        try {
            $response = $this->client->send($request, $options);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw $this->errorHandler->convertResponse($response, requestUri: $request->getUri());
        }

        return $response;
    }

    /**
     * @throws DatabaseError
     */
    private function decodeResponse(#[SensitiveParameter] ResponseInterface $response): mixed
    {
        try {
            return Json::decode((string) $response->getBody(), true);
        } catch (UnexpectedValueException $e) {
            throw new DatabaseError('Unable to parse the response data: '.$e->getMessage());
        }
    }
}

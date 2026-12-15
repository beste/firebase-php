<?php

declare(strict_types=1);

namespace Kreait\Firebase\RemoteConfig;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use Kreait\Firebase\Exception\RemoteConfigException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function array_filter;
use function in_array;
use function is_array;

/**
 * @internal
 */
final readonly class ApiClient
{
    private string $baseUri;

    public function __construct(
        string $projectId,
        private ClientInterface $client,
        private RemoteConfigApiExceptionConverter $errorHandler,
    ) {
        $this->baseUri = "https://firebaseremoteconfig.googleapis.com/v1/projects/{$projectId}/remoteConfig";
    }

    /**
     * @see https://firebase.google.com/docs/reference/remote-config/rest/v1/projects/getRemoteConfig
     *
     * @throws RemoteConfigException
     */
    public function getTemplate(VersionNumber|int|string|null $versionNumber = null): ResponseInterface
    {
        if (in_array($versionNumber, [null, '', '0'], true)) {
            $versionNumber = VersionNumber::fromValue(0);
        }

        return $this->requestApi('GET', 'remoteConfig', [
            'query' => [
                'version_number' => (string) $versionNumber,
            ],
        ]);
    }

    /**
     * @throws RemoteConfigException
     */
    public function validateTemplate(Template $template): ResponseInterface
    {
        return $this->putTemplate($template, validateOnly: true);
    }

    /**
     * @throws RemoteConfigException
     */
    public function publishTemplate(Template $template): ResponseInterface
    {
        return $this->putTemplate($template);
    }

    /**
     * @see https://firebase.google.com/docs/reference/remote-config/rest/v1/projects.remoteConfig/listVersions
     *
     * @throws RemoteConfigException
     */
    public function listVersions(FindVersions $query, ?string $nextPageToken = null): ResponseInterface
    {
        $lastVersionNumber = $query->lastVersionNumber();
        $pageSize = $query->pageSize();

        return $this->requestApi('GET', $this->baseUri.':listVersions', [
            'query' => array_filter([
                'startTime' => $query->since()?->format('Y-m-d\TH:i:s.v\Z'),
                'endTime' => $query->until()?->format('Y-m-d\TH:i:s.v\Z'),
                'endVersionNumber' => $lastVersionNumber instanceof VersionNumber ? (string) $lastVersionNumber : null,
                'pageSize' => $pageSize !== null ? (string) $pageSize : null,
                'pageToken' => $nextPageToken,
            ], static fn(?string $value): bool => $value !== null),
        ]);
    }

    /**
     * @throws RemoteConfigException
     */
    public function rollbackToVersion(VersionNumber $versionNumber): ResponseInterface
    {
        return $this->requestApi('POST', $this->baseUri.':rollback', [
            'json' => [
                'version_number' => (string) $versionNumber,
            ],
        ]);
    }

    /**
     * @throws RemoteConfigException
     */
    private function putTemplate(Template $template, bool $validateOnly = false): ResponseInterface
    {
        $options = [
            'headers' => [
                'Content-Type' => 'application/json; UTF-8',
                'If-Match' => $template->etag(),
            ],
            'body' => $this->encodeTemplate($template),
        ];

        if ($validateOnly) {
            $options['query'] = ['validate_only' => 'true'];
        }

        return $this->requestApi('PUT', 'remoteConfig', $options);
    }

    private function encodeTemplate(Template $template): string
    {
        $payload = $template->jsonSerialize();

        if (is_array($payload['parameters'])) {
            foreach ($payload['parameters'] as $name => $parameter) {
                if (isset($parameter['conditionalValues'])) {
                    $payload['parameters'][$name]['conditionalValues'] = (object) $parameter['conditionalValues'];
                }
            }

            $payload['parameters'] = (object) $payload['parameters'];
        }

        if (is_array($payload['parameterGroups'])) {
            foreach ($payload['parameterGroups'] as $groupName => $group) {
                if (isset($group['parameters'])) {
                    foreach ($group['parameters'] as $paramName => $parameter) {
                        if (isset($parameter['conditionalValues'])) {
                            $group['parameters'][$paramName]['conditionalValues'] = (object) $parameter['conditionalValues'];
                        }
                    }

                    $payload['parameterGroups'][$groupName]['parameters'] = (object) $group['parameters'];
                }
            }

            $payload['parameterGroups'] = (object) $payload['parameterGroups'];
        }

        return Json::encode($payload);
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $uri
     * @param array<string, mixed> $options
     *
     * @throws RemoteConfigException
     */
    private function requestApi(string $method, string $uri, array $options = []): ResponseInterface
    {
        $options['decode_content'] = 'gzip';
        $options['http_errors'] = true;

        try {
            $response = $this->client->request($method, $uri, $options);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        if ($response->getStatusCode() >= 400) {
            throw $this->errorHandler->convertException(RequestException::create(new Request($method, $uri), $response));
        }

        return $response;
    }
}

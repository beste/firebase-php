<?php

declare(strict_types=1);

namespace Kreait\Firebase\RemoteConfig;

use GuzzleHttp\ClientInterface;
use Kreait\Firebase\Exception\RemoteConfig\RemoteConfigError;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use Kreait\Firebase\Exception\RemoteConfigException;
use Kreait\Firebase\Util;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use Throwable;
use UnexpectedValueException;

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
    public function validateTemplate(#[SensitiveParameter] Template $template): ResponseInterface
    {
        return $this->putTemplate($template, validateOnly: true);
    }

    /**
     * @throws RemoteConfigException
     */
    public function publishTemplate(#[SensitiveParameter] Template $template): ResponseInterface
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
    private function putTemplate(#[SensitiveParameter] Template $template, bool $validateOnly = false): ResponseInterface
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

    private function encodeTemplate(#[SensitiveParameter] Template $template): string
    {
        $payload = $template->jsonSerialize();

        if (is_array($payload['parameters'])) {
            foreach ($payload['parameters'] as $name => $parameter) {
                if (isset($parameter['conditionalValues'])) {
                    $payload['parameters'][$name]['conditionalValues'] = Util::jsonObject($parameter['conditionalValues']);
                }
            }

            $payload['parameters'] = Util::jsonObject($payload['parameters']);
        }

        if (is_array($payload['parameterGroups'])) {
            foreach ($payload['parameterGroups'] as $groupName => $group) {
                if (isset($group['parameters'])) {
                    foreach ($group['parameters'] as $paramName => $parameter) {
                        if (isset($parameter['conditionalValues'])) {
                            $group['parameters'][$paramName]['conditionalValues'] = Util::jsonObject($parameter['conditionalValues']);
                        }
                    }

                    $payload['parameterGroups'][$groupName]['parameters'] = Util::jsonObject($group['parameters']);
                }
            }

            $payload['parameterGroups'] = Util::jsonObject($payload['parameterGroups']);
        }

        try {
            return Util::encodeJson($payload);
        } catch (UnexpectedValueException $e) {
            throw new RemoteConfigError('Unable to encode the Remote Config template: '.$e->getMessage());
        }
    }

    /**
     * @param non-empty-string $method
     * @param non-empty-string $uri
     * @param array<string, mixed> $options
     *
     * @throws RemoteConfigException
     */
    private function requestApi(string $method, string $uri, #[SensitiveParameter] array $options = []): ResponseInterface
    {
        $options['allow_redirects'] = false;
        $options['decode_content'] = 'gzip';
        $options['http_errors'] = false;

        try {
            $response = $this->client->request($method, $uri, $options);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw $this->errorHandler->convertResponse($response);
        }

        return $response;
    }
}

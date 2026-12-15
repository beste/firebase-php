<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use Kreait\Firebase\Exception\RemoteConfig\RemoteConfigError;
use Kreait\Firebase\Exception\RemoteConfig\VersionNotFound;
use Kreait\Firebase\RemoteConfig\ApiClient;
use Kreait\Firebase\RemoteConfig\Event\TemplatePublished;
use Kreait\Firebase\RemoteConfig\Event\TemplateRolledBack;
use Kreait\Firebase\RemoteConfig\FindVersions;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\RemoteConfig\Version;
use Kreait\Firebase\RemoteConfig\VersionNumber;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;
use Traversable;
use UnexpectedValueException;

use function array_is_list;
use function array_key_exists;
use function assert;
use function get_object_vars;
use function is_array;
use function is_string;
use function property_exists;

/**
 * @internal
 *
 * @phpstan-import-type RemoteConfigTemplateShape from Template
 */
final readonly class RemoteConfig implements Contract\RemoteConfig
{
    public function __construct(
        private ApiClient $client,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function get(Version|VersionNumber|int|string|null $versionNumber = null): Template
    {
        if ($versionNumber !== null) {
            $versionNumber = $this->ensureVersionNumber($versionNumber);
        }

        return $this->buildTemplateFromResponse($this->client->getTemplate($versionNumber));
    }

    public function validate(Template|array $template): void
    {
        $this->client->validateTemplate(Template::forRequest($template));
    }

    public function publish(Template|array $template): string
    {
        $response = $this->client->publishTemplate(Template::forRequest($template));
        $publishedTemplate = $this->buildTemplateFromResponse($response);
        $etag = $publishedTemplate->etag();
        assert($etag !== '');

        $this->eventDispatcher?->dispatch(new TemplatePublished($publishedTemplate, $etag));

        return $etag;
    }

    public function getVersion(VersionNumber|int|string $versionNumber): Version
    {
        $versionNumber = $this->ensureVersionNumber($versionNumber);

        foreach ($this->listVersions() as $version) {
            if ($version->versionNumber()->equalsTo($versionNumber)) {
                return $version;
            }
        }

        throw VersionNotFound::withVersionNumber($versionNumber);
    }

    public function rollbackToVersion(VersionNumber|int|string $versionNumber): Template
    {
        $versionNumber = $this->ensureVersionNumber($versionNumber);
        $activeTemplate = $this->buildTemplateFromResponse($this->client->rollbackToVersion($versionNumber));

        $this->eventDispatcher?->dispatch(new TemplateRolledBack($versionNumber, $activeTemplate));

        return $activeTemplate;
    }

    public function listVersions(FindVersions|array|null $query = null): Traversable
    {
        $query = $query instanceof FindVersions ? $query : FindVersions::fromArray((array) $query);
        $pageToken = null;
        $count = 0;
        $limit = $query->limit();

        do {
            $response = $this->client->listVersions($query, $pageToken);
            $result = $this->decodeResponse($response, 'versions');
            $versions = array_key_exists('versions', $result) ? $result['versions'] : [];

            if (!is_array($versions) || !array_is_list($versions)) {
                throw new RemoteConfigError('Expected API response field "versions" to be a list.');
            }

            foreach ($versions as $versionData) {
                if (!is_array($versionData)) {
                    throw new RemoteConfigError('Expected Remote Config version entry to be a JSON object.');
                }

                ++$count;

                try {
                    /** @var array{versionNumber: non-empty-string, updateTime: non-empty-string, updateUser: array{name?: non-empty-string, email?: non-empty-string, imageUrl?: non-empty-string}, description?: string|null, updateOrigin: non-empty-string, updateType: non-empty-string, rollbackSource?: non-empty-string} $versionData */
                    yield Version::fromArray($versionData);
                } catch (Throwable $e) {
                    throw new RemoteConfigError('Unable to parse Remote Config version data: '.$e->getMessage(), previous: $e);
                }

                if ($count === $limit) {
                    return;
                }
            }

            $pageToken = $result['nextPageToken'] ?? null;

            if ($pageToken !== null && !is_string($pageToken)) {
                throw new RemoteConfigError('Expected API response field "nextPageToken" to be a string.');
            }
        } while ($pageToken !== null && $pageToken !== '');
    }

    /**
     * @param Version|VersionNumber|positive-int|non-empty-string $value
     */
    private function ensureVersionNumber(Version|VersionNumber|int|string $value): VersionNumber
    {
        return match (true) {
            $value instanceof VersionNumber => $value,
            $value instanceof Version => $value->versionNumber(),
            default => VersionNumber::fromValue($value),
        };
    }

    private function buildTemplateFromResponse(ResponseInterface $response): Template
    {
        $etag = $response->getHeaderLine('ETag');
        $body = (string) $response->getBody();
        $decoded = $this->decodeObject($body);
        $this->assertValidTemplateObject($decoded);

        /** @var RemoteConfigTemplateShape $data */
        $data = Json::decode($body, true);

        try {
            return Template::fromArray($data, $etag !== '' ? $etag : '*');
        } catch (Throwable $e) {
            throw new RemoteConfigError('Unable to parse the Remote Config template: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidTemplateObject(stdClass $decoded): void
    {
        if (property_exists($decoded, 'conditions') && $decoded->conditions !== null) {
            if (!is_array($decoded->conditions)) {
                throw new RemoteConfigError('Expected API response field "conditions" to be a list.');
            }

            foreach ($decoded->conditions as $condition) {
                if (!($condition instanceof stdClass)) {
                    throw new RemoteConfigError('Expected each Remote Config condition to be a JSON object.');
                }
            }
        }

        if (property_exists($decoded, 'parameters') && $decoded->parameters !== null) {
            if (!($decoded->parameters instanceof stdClass)) {
                throw new RemoteConfigError('Expected API response field "parameters" to be a JSON object.');
            }

            $this->assertValidParametersMap($decoded->parameters);
        }

        if (property_exists($decoded, 'parameterGroups') && $decoded->parameterGroups !== null) {
            if (!($decoded->parameterGroups instanceof stdClass)) {
                throw new RemoteConfigError('Expected API response field "parameterGroups" to be a JSON object.');
            }

            foreach (get_object_vars($decoded->parameterGroups) as $group) {
                if (!($group instanceof stdClass)) {
                    throw new RemoteConfigError('Expected each Remote Config parameter group to be a JSON object.');
                }

                if (property_exists($group, 'parameters') && $group->parameters !== null) {
                    if (!($group->parameters instanceof stdClass)) {
                        throw new RemoteConfigError('Expected grouped "parameters" to be a JSON object.');
                    }

                    $this->assertValidParametersMap($group->parameters);
                }
            }
        }

        if (property_exists($decoded, 'version') && $decoded->version !== null && !($decoded->version instanceof stdClass)) {
            throw new RemoteConfigError('Expected API response field "version" to be a JSON object.');
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidParametersMap(stdClass $parameters): void
    {
        foreach (get_object_vars($parameters) as $parameter) {
            if (!($parameter instanceof stdClass)) {
                throw new RemoteConfigError('Expected each Remote Config parameter to be a JSON object.');
            }

            if (property_exists($parameter, 'conditionalValues') && $parameter->conditionalValues !== null) {
                if (!($parameter->conditionalValues instanceof stdClass)) {
                    throw new RemoteConfigError('Expected parameter "conditionalValues" to be a JSON object.');
                }

                foreach (get_object_vars($parameter->conditionalValues) as $conditionalValue) {
                    if (!($conditionalValue instanceof stdClass)) {
                        throw new RemoteConfigError('Expected each conditional value to be a JSON object.');
                    }
                }
            }
        }
    }

    /**
     * @param non-empty-string|null $listField
     *
     * @throws RemoteConfigError
     *
     * @return array<mixed>
     */
    private function decodeResponse(ResponseInterface $response, ?string $listField = null): array
    {
        $body = (string) $response->getBody();
        $decoded = $this->decodeObject($body);

        if ($listField !== null && property_exists($decoded, $listField) && !is_array($decoded->{$listField})) {
            throw new RemoteConfigError("Expected API response field \"{$listField}\" to be a list.");
        }

        return Json::decode($body, true);
    }

    /**
     * @throws RemoteConfigError
     */
    private function decodeObject(string $body): stdClass
    {
        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw new RemoteConfigError('Unable to parse the response data: '.$e->getMessage(), previous: $e);
        }

        if (!($decoded instanceof stdClass)) {
            throw new RemoteConfigError('Unable to parse the response data: expected a JSON object');
        }

        return $decoded;
    }
}

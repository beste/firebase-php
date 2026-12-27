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
use SensitiveParameter;
use stdClass;
use Throwable;
use Traversable;
use UnexpectedValueException;

use function array_is_list;
use function assert;
use function get_object_vars;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function property_exists;

/**
 * @internal
 *
 * @phpstan-import-type RemoteConfigTemplateShape from Template
 * @phpstan-import-type RemoteConfigVersionShape from Version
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

    public function validate(#[SensitiveParameter] Template|array $template): void
    {
        $this->client->validateTemplate(Template::forRequest($template));
    }

    public function publish(#[SensitiveParameter] Template|array $template): string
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
        $query = FindVersions::all()
            ->upToVersion($versionNumber)
            ->withPageSize(1)
            ->withLimit(1);

        foreach ($this->listVersions($query) as $version) {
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
        $seenPageTokens = [];
        $pageToken = null;
        $count = 0;
        $limit = $query->limit();

        do {
            $response = $this->client->listVersions($query, $pageToken);
            $page = $this->decodeVersionsResponse($response);

            foreach ($page['versions'] as $versionObject) {
                if (!($versionObject instanceof stdClass)) {
                    throw new RemoteConfigError('Expected Remote Config version entry to be a JSON object.');
                }

                $this->assertValidVersionObject($versionObject);

                ++$count;

                try {
                    /** @var RemoteConfigVersionShape $versionData */
                    $versionData = Util::objectToArray($versionObject);
                    $version = Version::fromArray($versionData);
                } catch (Throwable) {
                    throw new RemoteConfigError('Unable to parse Remote Config version data.');
                }

                yield $version;

                if ($count === $limit) {
                    return;
                }
            }

            $pageToken = $page['nextPageToken'];

            if ($pageToken !== null && $pageToken !== '') {
                if ($seenPageTokens[$pageToken] ?? false) {
                    throw new RemoteConfigError('The Remote Config API returned a repeated nextPageToken.');
                }

                $seenPageTokens[$pageToken] = true;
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

    private function buildTemplateFromResponse(#[SensitiveParameter] ResponseInterface $response): Template
    {
        $etag = $response->getHeaderLine('ETag');
        $decoded = $this->decodeObject((string) $response->getBody());
        $this->assertValidTemplateObject($decoded);

        /** @var RemoteConfigTemplateShape $data */
        $data = Util::objectToArray($decoded);

        try {
            return Template::fromArray($data, $etag !== '' ? $etag : '*');
        } catch (Throwable) {
            throw new RemoteConfigError('Unable to parse the Remote Config template.');
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidTemplateObject(#[SensitiveParameter] stdClass $decoded): void
    {
        if (isset($decoded->conditions)) {
            if (!is_array($decoded->conditions) || !array_is_list($decoded->conditions)) {
                throw new RemoteConfigError('Expected API response field "conditions" to be a list.');
            }

            foreach ($decoded->conditions as $condition) {
                if (!($condition instanceof stdClass)) {
                    throw new RemoteConfigError('Expected each Remote Config condition to be a JSON object.');
                }

                $this->assertValidConditionObject($condition);
            }
        }

        if (isset($decoded->parameters)) {
            if (!($decoded->parameters instanceof stdClass)) {
                throw new RemoteConfigError('Expected API response field "parameters" to be a JSON object.');
            }

            $this->assertValidParametersMap($decoded->parameters);
        }

        if (isset($decoded->parameterGroups)) {
            if (!($decoded->parameterGroups instanceof stdClass)) {
                throw new RemoteConfigError('Expected API response field "parameterGroups" to be a JSON object.');
            }

            foreach (get_object_vars($decoded->parameterGroups) as $group) {
                if (!($group instanceof stdClass)) {
                    throw new RemoteConfigError('Expected each Remote Config parameter group to be a JSON object.');
                }

                if (isset($group->parameters)) {
                    if (!($group->parameters instanceof stdClass)) {
                        throw new RemoteConfigError('Expected grouped "parameters" to be a JSON object.');
                    }

                    $this->assertValidParametersMap($group->parameters);
                }
            }
        }

        if (isset($decoded->version)) {
            if (!($decoded->version instanceof stdClass)) {
                throw new RemoteConfigError('Expected API response field "version" to be a JSON object.');
            }

            $this->assertValidVersionObject($decoded->version);
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidConditionObject(#[SensitiveParameter] stdClass $condition): void
    {
        $errors = [];

        if (!$this->isNonEmptyString($condition->name ?? null)) {
            $errors[] = 'name must be a non-empty string';
        }

        if (!$this->isNonEmptyString($condition->expression ?? null)) {
            $errors[] = 'expression must be a non-empty string';
        }

        if (isset($condition->tagColor) && !is_string($condition->tagColor)) {
            $errors[] = 'tagColor must be a string';
        }

        if ($errors !== []) {
            throw new RemoteConfigError('Invalid Remote Config condition data: '.implode('; ', $errors).'.');
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidVersionObject(#[SensitiveParameter] stdClass $version): void
    {
        $errors = [];

        if (!$this->isVersionNumberValue($version->versionNumber ?? null)) {
            $errors[] = 'versionNumber must be a non-empty string or non-negative integer';
        }

        $updateTime = $version->updateTime ?? null;
        if (!$this->isNonEmptyString($updateTime) && !is_int($updateTime)) {
            $errors[] = 'updateTime must be a non-empty string or integer';
        }

        if (!$this->isNonEmptyString($version->updateOrigin ?? null)) {
            $errors[] = 'updateOrigin must be a non-empty string';
        }

        if (!$this->isNonEmptyString($version->updateType ?? null)) {
            $errors[] = 'updateType must be a non-empty string';
        }

        $updateUser = $version->updateUser ?? null;
        if (!($updateUser instanceof stdClass) && $updateUser !== []) {
            $errors[] = 'updateUser must be a JSON object';
        }

        if (isset($version->description) && !is_string($version->description)) {
            $errors[] = 'description must be a string';
        }

        if (property_exists($version, 'rollbackSource') && !$this->isVersionNumberValue($version->rollbackSource)) {
            $errors[] = 'rollbackSource must be a non-empty string or non-negative integer';
        }

        if ($updateUser instanceof stdClass) {
            foreach (['name', 'email', 'imageUrl'] as $field) {
                if (isset($updateUser->{$field}) && !is_string($updateUser->{$field})) {
                    $errors[] = "updateUser.{$field} must be a string";
                }
            }
        }

        if ($errors !== []) {
            throw new RemoteConfigError('Invalid Remote Config version data: '.implode('; ', $errors).'.');
        }
    }

    /**
     * @throws RemoteConfigError
     */
    private function assertValidParametersMap(#[SensitiveParameter] stdClass $parameters): void
    {
        foreach (get_object_vars($parameters) as $parameter) {
            if (!($parameter instanceof stdClass)) {
                throw new RemoteConfigError('Expected each Remote Config parameter to be a JSON object.');
            }

            if (isset($parameter->defaultValue) && !($parameter->defaultValue instanceof stdClass)) {
                throw new RemoteConfigError('Expected parameter "defaultValue" to be a JSON object.');
            }

            if (isset($parameter->conditionalValues)) {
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
     * @throws RemoteConfigError
     *
     * @return array{versions: list<mixed>, nextPageToken: ?string}
     */
    private function decodeVersionsResponse(#[SensitiveParameter] ResponseInterface $response): array
    {
        $decoded = $this->decodeObject((string) $response->getBody());
        $versions = [];

        if (property_exists($decoded, 'versions')) {
            if (!is_array($decoded->versions) || !array_is_list($decoded->versions)) {
                throw new RemoteConfigError('Expected API response field "versions" to be a list.');
            }

            $versions = $decoded->versions;
        }

        $pageToken = $decoded->nextPageToken ?? null;

        if ($pageToken !== null && !is_string($pageToken)) {
            throw new RemoteConfigError('Expected API response field "nextPageToken" to be a string.');
        }

        return [
            'versions' => $versions,
            'nextPageToken' => $pageToken,
        ];
    }

    /**
     * @throws RemoteConfigError
     */
    private function decodeObject(#[SensitiveParameter] string $body): stdClass
    {
        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw new RemoteConfigError('Unable to parse the response data: '.$e->getMessage());
        }

        if (!($decoded instanceof stdClass)) {
            throw new RemoteConfigError('Unable to parse the response data: expected a JSON object');
        }

        return $decoded;
    }

    private function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    private function isVersionNumberValue(mixed $value): bool
    {
        return $this->isNonEmptyString($value) || (is_int($value) && $value >= 0);
    }
}

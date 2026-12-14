<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use Kreait\Firebase\Util;

use function http_build_query;

/**
 * @internal
 */
final readonly class AuthResourceUrlBuilder
{
    private const string DEFAULT_API_VERSION = 'v1';

    /**
     * @param non-empty-string $baseUrl
     */
    private function __construct(private string $baseUrl)
    {
    }

    /**
     * @param non-empty-string|null $version
     */
    public static function create(?string $version = null): self
    {
        return new self(self::buildBaseUrl($version));
    }

    /**
     * @param non-empty-string $projectId
     * @param non-empty-string|null $version
     */
    public static function forProject(string $projectId, ?string $version = null): self
    {
        return new self(self::buildBaseUrl($version).'/projects/'.$projectId);
    }

    /**
     * @param non-empty-string $projectId
     * @param non-empty-string $tenantId
     * @param non-empty-string|null $version
     */
    public static function forProjectAndTenant(string $projectId, string $tenantId, ?string $version = null): self
    {
        return new self(self::buildBaseUrl($version).'/projects/'.$projectId.'/tenants/'.$tenantId);
    }

    /**
     * @param non-empty-string|null $api
     * @param array<non-empty-string, scalar>|null $params
     *
     * @return non-empty-string
     */
    public function getUrl(?string $api = null, ?array $params = null): string
    {
        $url = $this->baseUrl.($api ?? '');

        if ($params !== null && $params !== []) {
            $url .= '?'.http_build_query($params);
        }

        return $url;
    }

    /**
     * @param non-empty-string|null $version
     *
     * @return non-empty-string
     */
    private static function buildBaseUrl(?string $version): string
    {
        $version ??= self::DEFAULT_API_VERSION;
        $emulatorHost = Util::authEmulatorHost();

        if ($emulatorHost !== null) {
            return "http://{$emulatorHost}/identitytoolkit.googleapis.com/{$version}";
        }

        return "https://identitytoolkit.googleapis.com/{$version}";
    }
}

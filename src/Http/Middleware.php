<?php

declare(strict_types=1);

namespace Kreait\Firebase\Http;

use Closure;
use GuzzleHttp\Psr7\Query;
use Kreait\Firebase\Util;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use SensitiveParameterValue;

use function array_merge;
use function ltrim;
use function str_ends_with;

/**
 * @internal
 */
final class Middleware
{
    /**
     * Ensures that the ".json" suffix is added to URIs.
     *
     * @return callable(callable): Closure
     */
    public static function ensureJsonSuffix(): callable
    {
        return static fn(callable $handler): Closure => static function (RequestInterface $request, #[SensitiveParameter] ?array $options = null) use ($handler) {
            $uri = $request->getUri();
            $path = '/'.ltrim($uri->getPath(), '/');

            if (!str_ends_with($path, '.json')) {
                $request = $request->withUri($uri->withPath($path.'.json'));
            }

            return $handler($request, $options);
        };
    }

    /**
     * @param array<string, mixed>|null $override
     *
     * @return callable(callable): Closure
     */
    public static function addDatabaseAuthVariableOverride(#[SensitiveParameter] ?array $override): callable
    {
        $box = new SensitiveParameterValue($override);

        return static fn(callable $handler): Closure => static function (RequestInterface $request, #[SensitiveParameter] ?array $options = null) use ($handler, $box) {
            $uri = $request->getUri();
            $query = Query::build(array_merge(Query::parse($uri->getQuery()), ['auth_variable_override' => Util::encodeJson($box->getValue())]));

            return $handler($request->withUri($uri->withQuery($query)), $options);
        };
    }
}

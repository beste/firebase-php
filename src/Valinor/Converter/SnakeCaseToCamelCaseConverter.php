<?php

declare(strict_types=1);

namespace Kreait\Firebase\Valinor\Converter;

use function lcfirst;
use function str_replace;
use function ucwords;

/**
 * @internal
 *
 * @see https://valinor-php.dev/latest/how-to/convert-input/#converting-keys-format-from-snake_case-to-camelcase
 */
final class SnakeCaseToCamelCaseConverter
{
    /**
     * @template T of object
     * @param iterable<mixed> $values
     * @param callable(iterable<mixed>): T $next
     * @return T
     */
    public function __invoke(iterable $values, callable $next): object
    {
        $converted = [];

        foreach ($values as $key => $value) {
            $converted[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = $value;
        }

        return $next($converted);
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Valinor;

use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Util;
use SensitiveParameter;
use SplFileObject;
use Throwable;
use UnexpectedValueException;

use function is_array;
use function is_int;
use function is_iterable;
use function iterator_to_array;
use function str_starts_with;

/**
 * @internal
 */
final class Source
{
    /**
     * @param iterable<mixed>|string $value
     *
     * @return array<mixed>
     */
    public static function parse(#[SensitiveParameter] iterable|string $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_iterable($value)) {
            return iterator_to_array($value);
        }

        if (str_starts_with($value, '{') || str_starts_with($value, '[')) {
            return self::json($value);
        }

        return self::file($value);
    }

    /**
     * @return array<mixed>
     */
    public static function file(string $value): array
    {
        try {
            $file = new SplFileObject($value);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                message: "Unable to open `$value`: {$e->getMessage()}",
                previous: $e,
            );
        }

        $fileSize = $file->getSize();
        $pathName = $file->getPathname();

        if (!is_int($fileSize)) {
            throw new InvalidArgumentException("Unable to get filesize of `$pathName`");
        }

        if ($fileSize < 1) {
            throw new InvalidArgumentException("The file `$pathName` is empty");
        }

        $content = $file->fread($fileSize);

        if ($content === false) {
            throw new InvalidArgumentException("Unable to read `$pathName`");
        }

        return self::json($content);
    }

    /**
     * @return array<mixed>
     */
    private static function json(#[SensitiveParameter] string $value): array
    {
        try {
            $decoded = Util::decodeJson($value, true);
        } catch (UnexpectedValueException $e) {
            throw new InvalidArgumentException("Invalid JSON source: {$e->getMessage()}");
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid JSON source: expected a JSON object or array');
        }

        return $decoded;
    }
}

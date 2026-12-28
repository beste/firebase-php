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
use function ltrim;
use function preg_match;
use function str_starts_with;
use function substr;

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

        $trimmed = self::trimJsonPrefix($value);

        if (self::looksLikeJson($trimmed)) {
            return self::json($trimmed);
        }

        return self::file($value);
    }

    /**
     * @return array<mixed>
     */
    public static function file(#[SensitiveParameter] string $value): array
    {
        if ($value === '' || preg_match('/[\0\r\n]/', $value) === 1) {
            throw new InvalidArgumentException('Unable to open source file: invalid path');
        }

        if (self::looksLikeJson(self::trimJsonPrefix($value))) {
            throw new InvalidArgumentException('Unable to open source file: invalid path');
        }

        try {
            $file = new SplFileObject($value);
        } catch (Throwable $e) {
            throw new InvalidArgumentException(
                message: "Unable to open `{$value}`: {$e->getMessage()}",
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

        return self::json(self::trimJsonPrefix($content));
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

    private static function trimJsonPrefix(#[SensitiveParameter] string $value): string
    {
        $value = ltrim($value, " \t\n\r\f\v");

        if (str_starts_with($value, "\xEF\xBB\xBF")) {
            $value = ltrim(substr($value, 3), " \t\n\r\f\v");
        }

        return $value;
    }

    private static function looksLikeJson(#[SensitiveParameter] string $trimmed): bool
    {
        return str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[');
    }
}

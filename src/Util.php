<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use SensitiveParameter;
use stdClass;
use UnexpectedValueException;

use function array_is_list;
use function get_object_vars;
use function getenv;
use function in_array;
use function is_array;
use function is_string;
use function putenv;

/**
 * @internal
 */
final class Util
{
    /**
     * @param non-empty-string $name
     *
     * @return non-empty-string|null
     */
    public static function getenv(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    /**
     * @param non-empty-string $name
     * @param non-empty-string $value
     */
    public static function putenv(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv("{$name}={$value}");
    }

    /**
     * @param non-empty-string $name
     */
    public static function rmenv(string $name): void
    {
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
    }

    /**
     * @return non-empty-string|null
     */
    public static function authEmulatorHost(): ?string
    {
        // Keep in sync with Kreait\Firebase\JWT\Util::authEmulatorHost(), which treats any
        // non-empty trimmed value (including '0') as emulator mode and skips signature verification.
        return self::getenv('FIREBASE_AUTH_EMULATOR_HOST');
    }

    /**
     * @return non-empty-string|null
     */
    public static function rtdbEmulatorHost(): ?string
    {
        $host = self::getenv('FIREBASE_DATABASE_EMULATOR_HOST');

        return $host !== '0' ? $host : null;
    }

    /**
     * @return non-empty-string|null
     */
    public static function firestoreEmulatorHost(): ?string
    {
        // Google's Firestore client reads the process environment without trimming.
        $host = getenv('FIRESTORE_EMULATOR_HOST');

        return !in_array($host, [false, '', '0'], true) ? $host : null;
    }

    /**
     * Encodes JSON while redacting the input from exception traces on failure.
     *
     * @throws UnexpectedValueException
     */
    public static function encodeJson(#[SensitiveParameter] mixed $data, ?int $options = null): string
    {
        try {
            return Json::encode($data, $options);
        } catch (UnexpectedValueException $e) {
            throw new UnexpectedValueException($e->getMessage());
        }
    }

    /**
     * Decodes JSON while exposing the true runtime mixed type (including JSON scalars).
     *
     * @throws UnexpectedValueException
     */
    public static function decodeJson(#[SensitiveParameter] string $json, bool $forceArray = true): mixed
    {
        return Json::decode($json, $forceArray);
    }

    /**
     * Ensures an array encodes as a JSON object without dropping NUL-prefixed keys.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>|stdClass
     */
    public static function jsonObject(#[SensitiveParameter] array $data): array|stdClass
    {
        return array_is_list($data) ? (object) $data : $data;
    }

    /**
     * Recursively converts a JSON-decoded stdClass tree into an associative array.
     *
     * @return array<mixed>
     */
    public static function objectToArray(#[SensitiveParameter] stdClass $object): array
    {
        $result = [];

        foreach (get_object_vars($object) as $key => $value) {
            $result[$key] = self::convertDecodedValue($value);
        }

        return $result;
    }

    private static function convertDecodedValue(#[SensitiveParameter] mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return self::objectToArray($value);
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::convertDecodedValue($item);
            }

            return $value;
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use Kreait\Firebase\JWT\Util as JwtUtil;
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
        $emulatorHost = JwtUtil::authEmulatorHost();

        return $emulatorHost !== '' ? $emulatorHost : null;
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
            // Drop the unredacted Beste\Json::encode() frame from the trace.
            throw new UnexpectedValueException($e->getMessage());
        }
    }

    /**
     * Decodes JSON while exposing the true runtime mixed type (including JSON scalars)
     * and redacting the input from exception traces on failure.
     *
     * @throws UnexpectedValueException
     */
    public static function decodeJson(#[SensitiveParameter] string $json, bool $forceArray = true): mixed
    {
        try {
            return Json::decode($json, $forceArray);
        } catch (UnexpectedValueException $e) {
            // Drop the unredacted Beste\Json::decode() frame from the trace.
            throw new UnexpectedValueException($e->getMessage());
        }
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

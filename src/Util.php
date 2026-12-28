<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use Kreait\Firebase\Exception\InvalidArgumentException;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_is_list;
use function count;
use function explode;
use function filter_var;
use function get_object_vars;
use function getenv;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function putenv;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/**
 * @internal
 */
final class Util
{
    private const array DISABLED_EMULATOR_HOSTS = [
        '0',
        'false',
        'off',
        'no',
        'null',
        'none',
        'disabled',
    ];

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
        return self::emulatorHost('FIREBASE_AUTH_EMULATOR_HOST');
    }

    /**
     * @return non-empty-string|null
     */
    public static function rtdbEmulatorHost(): ?string
    {
        return self::emulatorHost('FIREBASE_DATABASE_EMULATOR_HOST');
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
        } catch (Throwable $e) {
            throw new UnexpectedValueException('Unable to encode JSON data.', (int) $e->getCode());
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

    /**
     * @param non-empty-string $envVar
     *
     * @return non-empty-string|null
     */
    private static function emulatorHost(string $envVar): ?string
    {
        $host = self::getenv($envVar);

        if ($host === null) {
            return null;
        }

        if (in_array(strtolower($host), self::DISABLED_EMULATOR_HOSTS, true)) {
            return null;
        }

        if (!self::isValidEmulatorHost($host)) {
            throw new InvalidArgumentException("Invalid {$envVar} value.");
        }

        return $host;
    }

    private static function isValidEmulatorHost(string $value): bool
    {
        if (str_starts_with($value, '[')) {
            if (preg_match('/^\[(?<host>[^\]]+)\](?::(?<port>.*))?$/D', $value, $matches) !== 1) {
                return false;
            }

            if (filter_var($matches['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return false;
            }

            return !isset($matches['port']) || self::isValidPort($matches['port']);
        }

        $parts = explode(':', $value);
        $partCount = count($parts);

        if ($partCount > 2) {
            return false;
        }

        $host = $parts[0];

        if ($partCount === 2 && !self::isValidPort($parts[1])) {
            return false;
        }

        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }

        return self::isValidHostname($host);
    }

    private static function isValidPort(string $port): bool
    {
        if (preg_match('/^[0-9]{1,5}$/D', $port) !== 1) {
            return false;
        }

        $portNumber = (int) $port;

        return $portNumber >= 1 && $portNumber <= 65535;
    }

    private static function isValidHostname(string $host): bool
    {
        $normalized = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;

        if ($normalized === '' || strlen($normalized) > 253) {
            return false;
        }

        $labels = explode('.', $normalized);

        foreach ($labels as $label) {
            if (preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9_-]{0,61}[a-zA-Z0-9])?$/D', $label) !== 1) {
                return false;
            }
        }

        $lastLabel = $labels[count($labels) - 1];

        return preg_match('/^[0-9]+$/D', $lastLabel) !== 1;
    }
}

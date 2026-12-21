<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Kreait\Firebase\Exception\InvalidArgumentException;

use function count;
use function explode;
use function is_array;
use function trim;

/**
 * An immutable view of a database location. Use getValue() to read the data
 * or getChild() to inspect a relative path.
 */
final readonly class Snapshot
{
    /**
     * @internal
     */
    public function __construct(private Reference $reference, private mixed $value)
    {
    }

    /**
     * Returns the last path segment, or null at the root.
     */
    public function getKey(): ?string
    {
        return $this->reference->getKey();
    }

    public function getReference(): Reference
    {
        return $this->reference;
    }

    /**
     * Read a relative path such as "ada/name/first". Missing paths yield a snapshot with a null value.
     *
     * @throws InvalidArgumentException if the given child path is invalid
     */
    public function getChild(string $path): self
    {
        $path = trim($path, '/');

        return new self($this->reference->getChild($path), $this->findChildValue($path));
    }

    /**
     * A snapshot exists when its value is not null.
     */
    public function exists(): bool
    {
        return $this->value !== null;
    }

    /**
     * Returns true when the relative path has a non-null value.
     */
    public function hasChild(string $path): bool
    {
        return $this->findChildValue(trim($path, '/')) !== null;
    }

    public function hasChildren(): bool
    {
        return is_array($this->value) && $this->value !== [];
    }

    public function numChildren(): int
    {
        return is_array($this->value) ? count($this->value) : 0;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    private function findChildValue(string $path): mixed
    {
        return self::valueAt($this->value, explode('/', $path));
    }

    /**
     * @internal
     * @param list<string> $segments
     */
    public static function valueAt(mixed $value, array $segments): mixed
    {
        foreach ($segments as $segment) {
            if (!is_array($value)) {
                return null;
            }

            $value = $value[$segment] ?? null;
        }

        return $value;
    }
}

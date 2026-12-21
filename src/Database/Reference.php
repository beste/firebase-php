<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Kreait\Firebase\Database\Query\Sorter\Noop;
use Kreait\Firebase\Exception\DatabaseException;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\OutOfRangeException;
use Psr\Http\Message\UriInterface;
use Stringable;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function basename;
use function dirname;
use function is_array;
use function sprintf;
use function trim;

/**
 * A Reference represents a specific location in your database and can be used
 * for reading or writing data to that database location.
 */
final readonly class Reference implements Stringable
{
    /**
     * @internal
     */
    public function __construct(
        private UriInterface $uri,
        private ApiClient $apiClient,
    ) {
    }

    /**
     * Returns the absolute URL for this location.
     *
     * @see getUri()
     */
    public function __toString(): string
    {
        return (string) $this->uri;
    }

    /**
     * The last part of the current path.
     *
     * For example, "ada" is the key for https://sample-app.firebaseio.example.com/users/ada.
     *
     * The key of the root Reference is null.
     */
    public function getKey(): ?string
    {
        $key = basename($this->getPath());

        return $key !== '' ? $key : null;
    }

    /**
     * Returns the full path to a reference.
     */
    public function getPath(): string
    {
        return trim($this->uri->getPath(), '/');
    }

    /**
     * The parent location of a Reference.
     *
     * @throws OutOfRangeException if requested for the root Reference
     */
    public function getParent(): self
    {
        $path = $this->getPath();

        if ($path === '') {
            throw new OutOfRangeException('Cannot get parent of root reference');
        }

        $parent = dirname($path);

        return $parent === '.' ? $this->getRoot() : new self($this->uri->withPath('/'.$parent), $this->apiClient);
    }

    /**
     * The root location of a Reference.
     */
    public function getRoot(): self
    {
        return new self($this->uri->withPath('/'), $this->apiClient);
    }

    /**
     * Gets a Reference for the location at the specified relative path.
     *
     * The relative path can either be a simple child name (for example, "ada")
     * or a deeper slash-separated path (for example, "ada/name/first").
     *
     * @throws InvalidArgumentException if the path is invalid
     */
    public function getChild(string $path): self
    {
        $childPath = '/'.trim($this->getPath().'/'.trim($path, '/'), '/');

        try {
            return new self($this->uri->withPath($childPath), $this->apiClient);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgumentException(message: $e->getMessage(), previous: $e);
        }
    }

    /**
     * @see Query::orderByChild()
     */
    public function orderByChild(string $path): Query
    {
        return $this->query()->orderByChild($path);
    }

    /**
     * @see Query::orderByKey()
     */
    public function orderByKey(): Query
    {
        return $this->query()->orderByKey();
    }

    /**
     * @see Query::orderByValue()
     */
    public function orderByValue(): Query
    {
        return $this->query()->orderByValue();
    }

    /**
     * @see Query::limitToFirst()
     */
    public function limitToFirst(int $limit): Query
    {
        return $this->query()->limitToFirst($limit);
    }

    /**
     * @see Query::limitToLast()
     */
    public function limitToLast(int $limit): Query
    {
        return $this->query()->limitToLast($limit);
    }

    /**
     * @see Query::startAt()
     */
    public function startAt(bool|string|int|float $value): Query
    {
        return $this->query()->startAt($value);
    }

    /**
     * @see Query::startAfter()
     */
    public function startAfter(bool|string|int|float $value): Query
    {
        return $this->query()->startAfter($value);
    }

    /**
     * @see Query::endAt()
     */
    public function endAt(bool|string|int|float $value): Query
    {
        return $this->query()->endAt($value);
    }

    /**
     * @see Query::endBefore()
     */
    public function endBefore(bool|string|int|float $value): Query
    {
        return $this->query()->endBefore($value);
    }

    /**
     * @see Query::equalTo()
     */
    public function equalTo(bool|string|int|float $value): Query
    {
        return $this->query()->equalTo($value);
    }

    /**
     * @see Query::shallow()
     */
    public function shallow(): Query
    {
        return $this->query()->shallow();
    }

    /**
     * Returns the keys of a reference's children.
     *
     * @throws DatabaseException if the API reported an error
     * @throws OutOfRangeException if the reference has no children with keys
     *
     * @return string[]
     */
    public function getChildKeys(): array
    {
        $snapshot = $this->shallow()->getSnapshot();

        if (is_array($value = $snapshot->getValue())) {
            return array_map(strval(...), array_keys($value));
        }

        throw new OutOfRangeException(sprintf('%s has no children with keys', $this));
    }

    /**
     * Convenience method for {@see getSnapshot()}->getValue().
     *
     * @throws DatabaseException if the API reported an error
     */
    public function getValue(): mixed
    {
        return $this->getSnapshot()->getValue();
    }

    /**
     * Replace this location and its children. Passing null removes them.
     *
     * @throws DatabaseException
     */
    public function set(mixed $value): self
    {
        if ($value === null) {
            return $this->remove();
        }

        $this->apiClient->set($this->uri->getPath(), $value);

        return $this;
    }

    /**
     * Returns a data snapshot of the current location.
     *
     * @throws DatabaseException if the API reported an error
     */
    public function getSnapshot(): Snapshot
    {
        $value = $this->apiClient->get($this->uri->getPath());

        return new Snapshot($this, $value);
    }

    /**
     * Create a child with a unique, time-ordered key and return its reference.
     * Without a value, the child remains empty.
     *
     * @throws DatabaseException
     */
    public function push(mixed $value = null): self
    {
        $value ??= [];

        $newKey = $this->apiClient->push($this->uri->getPath(), $value);
        $newPath = sprintf('%s/%s', $this->uri->getPath(), $newKey);

        return new self($this->uri->withPath($newPath), $this->apiClient);
    }

    /**
     * Delete this location and its children.
     *
     * @throws DatabaseException
     */
    public function remove(): self
    {
        $this->apiClient->remove($this->uri->getPath());

        return $this;
    }

    /**
     * Delete the given paths and their children.
     *
     * @param string[] $keys Paths relative to this reference
     *
     * @throws DatabaseException
     */
    public function removeChildren(array $keys): self
    {
        return $this->update(array_fill_keys($keys, null));
    }

    /**
     * Update only the given relative paths. A null value deletes that path.
     *
     * @param array<mixed> $values
     *
     * @throws DatabaseException
     */
    public function update(array $values): self
    {
        $this->apiClient->update($this->uri->getPath(), $values);

        return $this;
    }

    /**
     * Returns the encoded URL. Append '.json' to read it through the REST API.
     */
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    /**
     * Returns a new query for the current reference.
     */
    private function query(): Query
    {
        return new Query($this, $this->apiClient, [], new Noop());
    }
}

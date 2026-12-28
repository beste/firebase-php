<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Beste\Json;
use GuzzleHttp\Psr7\Query as GuzzleQuery;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\UnsupportedQuery;
use Kreait\Firebase\Exception\DatabaseException;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Stringable;

use function array_keys;
use function array_merge;
use function assert;
use function explode;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ksort;
use function strcmp;
use function usort;

/**
 * Filter and sort a reference's children. Only one orderBy method can be used per query.
 * Read the result with getSnapshot() or getValue().
 */
final readonly class Query implements Stringable
{
    /**
     * @internal
     *
     * @param array<string, int|string> $queryParams
     * @param 'key'|'value'|'child'|null $orderBy
     */
    public function __construct(
        private Reference $reference,
        private ApiClient $apiClient,
        private array $queryParams = [],
        private ?string $orderBy = null,
        private ?string $orderByChildKey = null,
    ) {
    }

    /**
     * Returns the absolute URL for this location.
     *
     * @see getUri()
     */
    public function __toString(): string
    {
        return (string) $this->getUri();
    }

    /**
     * Returns a Reference to the Query's location.
     */
    public function getReference(): Reference
    {
        return $this->reference;
    }

    /**
     * Returns a data snapshot of the current location.
     *
     * @throws UnsupportedQuery if an error occurred
     */
    public function getSnapshot(): Snapshot
    {
        $uri = $this->getUri();

        $pathAndQuery = $uri->getPath().'?'.$uri->getQuery();

        try {
            $value = $this->apiClient->get($pathAndQuery);
        } catch (DatabaseNotFound $e) {
            throw $e;
        } catch (DatabaseException $e) {
            throw new UnsupportedQuery(
                query: $this,
                message: $e->getMessage(),
                previous: $e->getPrevious() ?? $e,
            );
        }

        if (is_array($value)) {
            $value = $this->sort($value);
        }

        return new Snapshot($this->reference, $value);
    }

    /**
     * Convenience method for {@see getSnapshot()}->getValue().
     *
     * @throws UnsupportedQuery if an error occurred
     */
    public function getValue(): mixed
    {
        return $this->getSnapshot()->getValue();
    }

    /**
     * Include children up to and including the given value.
     */
    public function endAt(float|bool|int|string $value): self
    {
        return $this->withQueryParam('endAt', Json::encode($value));
    }

    /**
     * Creates a Query with the specified ending point (exclusive).
     */
    public function endBefore(float|bool|int|string $value): self
    {
        return $this->withQueryParam('endBefore', Json::encode($value));
    }

    /**
     * Creates a Query which includes children which match the specified value.
     */
    public function equalTo(float|bool|int|string $value): self
    {
        return $this->withQueryParam('equalTo', Json::encode($value));
    }

    /**
     * Creates a Query with the specified starting point (inclusive).
     */
    public function startAt(float|bool|int|string $value): self
    {
        return $this->withQueryParam('startAt', Json::encode($value));
    }

    /**
     * Creates a Query with the specified starting point (exclusive).
     */
    public function startAfter(float|bool|int|string $value): self
    {
        return $this->withQueryParam('startAfter', Json::encode($value));
    }

    /**
     * Generates a new Query limited to the first specific number of children.
     */
    public function limitToFirst(int $limit): self
    {
        return $this->withLimit('limitToFirst', $limit);
    }

    /**
     * Generates a new Query object limited to the last specific number of children.
     */
    public function limitToLast(int $limit): self
    {
        return $this->withLimit('limitToLast', $limit);
    }

    /**
     * Sort by the value at a relative child path.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByChild(string $childKey): self
    {
        return $this->withOrder(Json::encode($childKey), 'child', $childKey);
    }

    /**
     * Sort children by key.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByKey(): self
    {
        return $this->withOrder('"$key"', 'key');
    }

    /**
     * Sort scalar children by value.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByValue(): self
    {
        return $this->withOrder('"$value"', 'value');
    }

    /**
     * Return child keys with true as each value. Scalar values are returned unchanged.
     *
     * @see https://firebase.google.com/docs/reference/rest/database/#section-param-shallow
     */
    public function shallow(): self
    {
        return $this->withQueryParam('shallow', 'true');
    }

    /**
     * Returns the encoded URL. Append '.json' to read it through the REST API.
     */
    public function getUri(): UriInterface
    {
        $uri = $this->reference->getUri();

        if ($this->queryParams === []) {
            return $uri;
        }

        $params = array_merge(GuzzleQuery::parse($uri->getQuery()), $this->queryParams);

        return $uri->withQuery(GuzzleQuery::build($params));
    }

    private function withLimit(string $param, int $limit): self
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Limit must be 1 or greater');
        }

        return $this->withQueryParam($param, $limit);
    }

    private function withQueryParam(string $key, int|string $value): self
    {
        $queryParams = $this->queryParams;
        $queryParams[$key] = $value;

        return new self($this->reference, $this->apiClient, $queryParams, $this->orderBy, $this->orderByChildKey);
    }

    /**
     * @param 'key'|'value'|'child' $orderBy
     */
    private function withOrder(string $paramValue, string $orderBy, ?string $childKey = null): self
    {
        if ($this->orderBy !== null) {
            throw new UnsupportedQuery($this, 'This query is already ordered.');
        }

        return new self(
            $this->reference,
            $this->apiClient,
            ['orderBy' => $paramValue, ...$this->queryParams],
            $orderBy,
            $childKey,
        );
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function sort(array $value): array
    {
        if ($this->orderBy === 'key') {
            ksort($value);

            return $value;
        }

        if ($this->orderBy === 'value') {
            return $this->sortByValues($value, $value);
        }

        if ($this->orderBy === 'child' && $this->orderByChildKey !== null) {
            return $this->sortByChild($value, $this->orderByChildKey);
        }

        return $value;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private function sortByChild(array $value, string $childKey): array
    {
        $segments = explode('/', $childKey);

        $sortKeys = [];
        foreach ($value as $key => $child) {
            $sortKeys[$key] = Snapshot::valueAt($child, $segments);
        }

        return $this->sortByValues($value, $sortKeys);
    }

    /**
     * @param array<mixed> $value
     * @param array<mixed> $sortKeys
     *
     * @return array<mixed>
     */
    private function sortByValues(array $value, array $sortKeys): array
    {
        $keys = array_keys($sortKeys);

        usort($keys, fn(int|string $keyA, int|string $keyB): int => $this->compareValues(
            $sortKeys[$keyA],
            $sortKeys[$keyB],
            $keyA,
            $keyB,
        ));

        $sorted = [];
        foreach ($keys as $key) {
            $sorted[$key] = $value[$key];
        }

        return $sorted;
    }

    private function compareValues(mixed $a, mixed $b, int|string $keyA, int|string $keyB): int
    {
        $rankA = $this->valueRank($a);
        $rankB = $this->valueRank($b);

        if ($rankA !== $rankB) {
            return $rankA <=> $rankB;
        }

        if ($rankA === 3) {
            return $a <=> $b;
        }

        if ($rankA === 4) {
            assert(is_string($a));
            assert(is_string($b));

            return strcmp($a, $b);
        }

        if ($rankA === 5) {
            return $this->compareKeys($keyA, $keyB);
        }

        return 0;
    }

    private function compareKeys(int|string $keyA, int|string $keyB): int
    {
        $intA = $this->isInt32Key($keyA);
        $intB = $this->isInt32Key($keyB);

        if ($intA && $intB) {
            return $keyA <=> $keyB;
        }

        if ($intA !== $intB) {
            return $intB <=> $intA;
        }

        return strcmp((string) $keyA, (string) $keyB);
    }

    private function isInt32Key(int|string $key): bool
    {
        return is_int($key) && $key >= -2147483648 && $key <= 2147483647;
    }

    private function valueRank(mixed $value): int
    {
        return match (true) {
            $value === null => 0,
            $value === false => 1,
            $value === true => 2,
            is_int($value), is_float($value) => 3,
            is_string($value) => 4,
            default => 5,
        };
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Beste\Json;
use Closure;
use GuzzleHttp\Psr7\Query as GuzzleQuery;
use Kreait\Firebase\Exception\Database\DatabaseNotFound;
use Kreait\Firebase\Exception\Database\UnsupportedQuery;
use Kreait\Firebase\Exception\DatabaseException;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Stringable;

use function array_map;
use function array_merge;
use function asort;
use function explode;
use function is_array;
use function ksort;
use function uksort;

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
     * @param (Closure(array<mixed>): array<mixed>)|null $sorter
     */
    public function __construct(
        private Reference $reference,
        private ApiClient $apiClient,
        private array $queryParams = [],
        private ?Closure $sorter = null,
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
                previous: $e->getPrevious()
            );
        }

        if (is_array($value) && $this->sorter instanceof Closure) {
            $value = ($this->sorter)($value);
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
        $segments = explode('/', $childKey);

        return $this->withOrder(
            Json::encode($childKey),
            static function (array $value) use ($segments): array {
                $keys = array_map(static fn(mixed $child): mixed => Snapshot::valueAt($child, $segments), $value);
                uksort($value, static fn($a, $b): int => $keys[$a] <=> $keys[$b]);

                return $value;
            },
        );
    }

    /**
     * Sort children by key.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByKey(): self
    {
        return $this->withOrder('"$key"', static function (array $value): array {
            ksort($value);

            return $value;
        });
    }

    /**
     * Sort scalar children by value.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByValue(): self
    {
        return $this->withOrder('"$value"', static function (array $value): array {
            asort($value);

            return $value;
        });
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

        return new self($this->reference, $this->apiClient, $queryParams, $this->sorter);
    }

    /**
     * @param Closure(array<mixed>): array<mixed> $sorter
     */
    private function withOrder(string $orderBy, Closure $sorter): self
    {
        if ($this->sorter instanceof Closure) {
            throw new UnsupportedQuery($this, 'This query is already ordered.');
        }

        return new self(
            $this->reference,
            $this->apiClient,
            ['orderBy' => $orderBy, ...$this->queryParams],
            $sorter,
        );
    }
}

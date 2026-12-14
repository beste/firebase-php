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

use function array_merge;
use function asort;
use function is_array;
use function JmesPath\search;
use function ksort;
use function sprintf;
use function str_replace;
use function uasort;

/**
 * A Query sorts and filters the data at a database location so only a subset of the child data is included.
 * This can be used to order a collection of data by some attribute (e.g. height of dinosaurs) as well as
 * to restrict a large list of items (e.g. chat messages) down to a number suitable for synchronizing
 * to the client. Queries are created by chaining together one or more of the filter methods
 * defined here.
 *
 * Just as with a Reference, you can receive data from a Query by using the
 * {@see getSnapshot()} or {@see getValue()} method. You will only receive
 * Snapshots for the subset of the data that matches your query.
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
     * Creates a Query with the specified ending point.
     *
     * The ending point is inclusive, so children with exactly
     * the specified value will be included in the query.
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
     * Generates a new Query object ordered by the specified child key.
     *
     * Queries can only order by one key at a time. Calling orderBy*() multiple times on
     * the same query is an error.
     *
     * @throws UnsupportedQuery if the query is already ordered
     */
    public function orderByChild(string $childKey): self
    {
        $expression = str_replace('/', '.', $childKey);

        return $this->withOrder(
            sprintf('"%s"', $childKey),
            static function (array $value) use ($expression): array {
                uasort($value, static fn($a, $b): int => search($expression, $a) <=> search($expression, $b));

                return $value;
            },
        );
    }

    /**
     * Generates a new Query object ordered by key.
     *
     * Sorts the results of a query by their ascending key value.
     *
     * Queries can only order by one key at a time. Calling orderBy*() multiple times on
     * the same query is an error.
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
     * Generates a new Query object ordered by child values.
     *
     * If the children of a query are all scalar values (numbers or strings), you can order the results
     * by their (ascending) values.
     *
     * Queries can only order by one key at a time. Calling orderBy*() multiple times on
     * the same query is an error.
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
     * This is an advanced feature, designed to help you work with large datasets without needing to download
     * everything. Set this to true to limit the depth of the data returned at a location. If the data at
     * the location is a JSON primitive (string, number or boolean), its value will simply be returned.
     *
     * If the data snapshot at the location is a JSON object, the values for each key will be
     * truncated to true.
     *
     * @see https://firebase.google.com/docs/reference/rest/database/#section-param-shallow
     */
    public function shallow(): self
    {
        return $this->withQueryParam('shallow', 'true');
    }

    /**
     * Returns the absolute URL for this location.
     *
     * This method returns a URL that is ready to be put into a browser, curl command, or a
     * {@see Database::getReferenceFromUrl()} call. Since all of those expect the URL
     * to be url-encoded, toString() returns an encoded URL.
     *
     * Append '.json' to the URL when typed into a browser to download JSON formatted data.
     * If the location is secured (not publicly readable) you will get a permission-denied error.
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

        return new self(
            $this->reference,
            $this->apiClient,
            $queryParams,
            $this->sorter,
        );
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

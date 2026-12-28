<?php

declare(strict_types=1);

namespace Kreait\Firebase\Database;

use Kreait\Firebase\Exception\Database\ReferenceHasNotBeenSnapshotted;
use Kreait\Firebase\Exception\Database\TransactionFailed;
use Kreait\Firebase\Exception\DatabaseException;
use Kreait\Firebase\Exception\InvalidArgumentException;

use function array_key_exists;

final class Transaction
{
    /**
     * @var array<string, string>
     */
    private array $etags = [];

    /**
     * @internal
     */
    public function __construct(private readonly ApiClient $apiClient, private readonly string $host)
    {
    }

    /**
     * @throws DatabaseException
     */
    public function snapshot(Reference $reference): Snapshot
    {
        $path = $this->path($reference);

        $result = $this->apiClient->getWithETag($path);

        $this->etags[$path] = $result['etag'];

        return new Snapshot($reference, $result['value']);
    }

    /**
     * @throws ReferenceHasNotBeenSnapshotted
     * @throws TransactionFailed
     */
    public function set(Reference $reference, mixed $value): void
    {
        $path = $this->path($reference);
        $etag = $this->etagFor($path, $reference);

        try {
            $newEtag = $this->apiClient->setWithEtag($path, $value, $etag);
        } catch (DatabaseException $e) {
            throw TransactionFailed::onReference($reference, $e);
        }

        $this->updateEtag($path, $newEtag);
    }

    /**
     * @throws ReferenceHasNotBeenSnapshotted
     * @throws TransactionFailed
     */
    public function remove(Reference $reference): void
    {
        $path = $this->path($reference);
        $etag = $this->etagFor($path, $reference);

        try {
            $newEtag = $this->apiClient->removeWithEtag($path, $etag);
        } catch (DatabaseException $e) {
            throw TransactionFailed::onReference($reference, $e);
        }

        $this->updateEtag($path, $newEtag);
    }

    private function updateEtag(string $path, ?string $etag): void
    {
        if ($etag !== null) {
            $this->etags[$path] = $etag;

            return;
        }

        unset($this->etags[$path]);
    }

    private function path(Reference $reference): string
    {
        if ($reference->getUri()->getHost() !== $this->host) {
            throw new InvalidArgumentException('The reference belongs to a different database.');
        }

        return '/'.$reference->getPath();
    }

    /**
     * @throws ReferenceHasNotBeenSnapshotted
     */
    private function etagFor(string $path, Reference $reference): string
    {
        if (array_key_exists($path, $this->etags)) {
            return $this->etags[$path];
        }

        throw new ReferenceHasNotBeenSnapshotted($reference);
    }
}

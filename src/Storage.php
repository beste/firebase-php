<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;

/**
 * @internal
 */
final class Storage implements Contract\Storage
{
    /**
     * @var Bucket[]
     */
    private array $buckets = [];

    public function __construct(
        private readonly StorageClient $storageClient,
        private readonly string $defaultBucket,
    ) {
    }

    public function getStorageClient(): StorageClient
    {
        return $this->storageClient;
    }

    public function getBucket(?string $name = null): Bucket
    {
        $name ??= $this->defaultBucket;

        return $this->buckets[$name] ??= $this->storageClient->bucket($name);
    }
}

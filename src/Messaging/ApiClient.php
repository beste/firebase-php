<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise\PromiseInterface;
use Iterator;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;

/**
 * @internal
 */
final readonly class ApiClient
{
    public function __construct(
        private ClientInterface $client,
        private string $projectId,
        private RequestFactory $requestFactory,
    ) {
    }

    /**
     * @param array<mixed> $message
     */
    public function createSendRequestForMessage(#[SensitiveParameter] array $message, bool $validateOnly): RequestInterface
    {
        return $this->requestFactory->createRequest($message, $this->projectId, $validateOnly);
    }

    /**
     * @param list<RequestInterface>|Iterator<RequestInterface> $requests
     * @param array<string, mixed> $config
     */
    public function pool(#[SensitiveParameter] array|Iterator $requests, array $config): PromiseInterface
    {
        $options = $config['options'] ?? [];
        $options['http_errors'] = false;
        $options['allow_redirects'] = false;
        $config['options'] = $options;

        $pool = new Pool($this->client, $requests, $config);

        return $pool->promise();
    }
}

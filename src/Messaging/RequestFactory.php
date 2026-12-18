<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Kreait\Firebase\Util;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use SensitiveParameter;
use stdClass;

use function is_array;

/**
 * @internal
 */
final readonly class RequestFactory
{
    private bool $environmentSupportsHTTP2;

    public function __construct(
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
    ) {
        $this->environmentSupportsHTTP2 = $this->environmentSupportsHTTP2();
    }

    /** @param array<mixed>|stdClass $message */
    public function createRequest(#[SensitiveParameter] array|stdClass $message, string $projectId, bool $validateOnly): RequestInterface
    {
        $request = $this->requestFactory
            ->createRequest(
                'POST',
                'https://fcm.googleapis.com/v1/projects/'.$projectId.'/messages:send',
            )
        ;

        if ($this->environmentSupportsHTTP2) {
            $request = $request->withProtocolVersion('2.0');
        }

        $payload = ['message' => $this->normalizeDataMaps($message)];

        if ($validateOnly) {
            $payload['validate_only'] = true;
        }

        $body = $this->streamFactory->createStream(Util::encodeJson($payload));

        return $request
            ->withBody($body)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('Content-Length', (string) $body->getSize())
            ->withHeader('Accept', 'application/json, text/plain;q=0.9')
        ;
    }

    /**
     * @param array<mixed>|stdClass $message
     *
     * @return array<mixed>|stdClass
     */
    private function normalizeDataMaps(#[SensitiveParameter] array|stdClass $message): array|stdClass
    {
        if (is_array($message)) {
            if (is_array($message['data'] ?? null)) {
                $message['data'] = Util::jsonObject($message['data']);
            }

            foreach (['android', 'webpush'] as $section) {
                if (isset($message[$section])) {
                    $message[$section] = $this->normalizeSectionData($message[$section]);
                }
            }

            return $message;
        }

        $copy = clone $message;

        if (is_array($copy->data ?? null)) {
            $copy->data = Util::jsonObject($copy->data);
        }

        foreach (['android', 'webpush'] as $section) {
            if (isset($copy->{$section})) {
                $copy->{$section} = $this->normalizeSectionData($copy->{$section});
            }
        }

        return $copy;
    }

    private function normalizeSectionData(#[SensitiveParameter] mixed $section): mixed
    {
        if (is_array($section)) {
            if (is_array($section['data'] ?? null)) {
                $section['data'] = Util::jsonObject($section['data']);
            }

            return $section;
        }

        if ($section instanceof stdClass && is_array($section->data ?? null)) {
            $copy = clone $section;
            $copy->data = Util::jsonObject($copy->data);

            return $copy;
        }

        return $section;
    }

    /**
     * @see https://github.com/microsoftgraph/msgraph-sdk-php/issues/854
     * @see https://github.com/microsoftgraph/msgraph-sdk-php/pull/1120
     *
     * @codeCoverageIgnore
     */
    private function environmentSupportsHTTP2(): bool
    {
        if (!extension_loaded('curl')) {
            return false;
        }

        if (!defined('CURL_VERSION_HTTP2')) {
            return false;
        }

        $features = curl_version()["features"] ?? null;

        return ($features & CURL_VERSION_HTTP2) === CURL_VERSION_HTTP2;
    }
}

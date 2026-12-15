<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Beste\Json;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use stdClass;

use function array_is_list;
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

    /** @param Message|array<mixed>|stdClass $message */
    public function createRequest(Message|array|stdClass $message, string $projectId, bool $validateOnly): RequestInterface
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

        $body = $this->streamFactory->createStream(Json::encode($payload));

        return $request
            ->withBody($body)
            ->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('Content-Length', (string) $body->getSize())
            ->withHeader('Accept', 'application/json, text/plain;q=0.9')
        ;
    }

    /**
     * @param Message|array<mixed>|stdClass $message
     *
     * @return Message|array<mixed>|stdClass
     */
    private function normalizeDataMaps(Message|array|stdClass $message): Message|array|stdClass
    {
        if (is_array($message)) {
            if (is_array($message['data'] ?? null) && array_is_list($message['data'])) {
                $message['data'] = (object) $message['data'];
            }

            foreach (['android', 'webpush'] as $section) {
                if (isset($message[$section])) {
                    $message[$section] = $this->normalizeSectionData($message[$section]);
                }
            }

            return $message;
        }

        if ($message instanceof stdClass) {
            $copy = clone $message;

            if (is_array($copy->data ?? null) && array_is_list($copy->data)) {
                $copy->data = (object) $copy->data;
            }

            foreach (['android', 'webpush'] as $section) {
                if (isset($copy->{$section})) {
                    $copy->{$section} = $this->normalizeSectionData($copy->{$section});
                }
            }

            return $copy;
        }

        return $message;
    }

    private function normalizeSectionData(mixed $section): mixed
    {
        if (is_array($section)) {
            if (is_array($section['data'] ?? null) && array_is_list($section['data'])) {
                $section['data'] = (object) $section['data'];
            }

            return $section;
        }

        if ($section instanceof stdClass && is_array($section->data ?? null) && array_is_list($section->data)) {
            $copy = clone $section;
            $copy->data = (object) $copy->data;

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

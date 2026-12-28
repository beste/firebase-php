<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;

use function array_filter;
use function array_key_exists;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * @see https://tools.ietf.org/html/rfc8030#section-5.3 Web Push Message Urgency
 *
 * @phpstan-type WebPushHeadersShape array{
 *     TTL?: positive-int|numeric-string|null,
 *     Urgency?: self::URGENCY_*
 * }
 *
 * @see https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages#webpushfcmoptions WebPush FCM Options
 *
 * @phpstan-type WebPushFcmOptionsShape array{
 *     link?: non-empty-string,
 *     analytics_label?: non-empty-string
 * }
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/Notification/Notification#syntax WebPush Notification Syntax
 *
 * @phpstan-type WebPushNotificationShape array{
 *     title: string|null,
 *     dir?: 'ltr'|'rtl'|'auto',
 *     lang?: string,
 *     badge?: non-empty-string,
 *     body?: non-empty-string,
 *     tag?: non-empty-string,
 *     icon?: non-empty-string,
 *     image?: non-empty-string,
 *     data?: mixed,
 *     vibrate?: list<positive-int>,
 *     renotify?: bool,
 *     requireInteraction?: bool,
 *     actions?: list<array{
 *         action: non-empty-string,
 *         title: non-empty-string,
 *         icon: non-empty-string
 *     }>,
 *     silent?: bool
 * }
 *
 * @see https://firebase.google.com/docs/reference/fcm/rest/v1/projects.messages#webpushconfig WebPush Config Syntax
 *
 * @phpstan-type WebPushConfigShape array{
 *     headers?: WebPushHeadersShape,
 *     data?: array<non-empty-string, non-empty-string>,
 *     notification?: WebPushNotificationShape,
 *     fcm_options?: WebPushFcmOptionsShape
 * }
 */
final class WebPushConfig implements JsonSerializable
{
    private const string URGENCY_VERY_LOW = 'very-low';

    private const string URGENCY_LOW = 'low';

    private const string URGENCY_NORMAL = 'normal';

    private const string URGENCY_HIGH = 'high';

    private const array VALID_URGENCIES = [
        self::URGENCY_VERY_LOW,
        self::URGENCY_LOW,
        self::URGENCY_NORMAL,
        self::URGENCY_HIGH,
    ];

    /**
     * @param WebPushConfigShape $config
     */
    private function __construct(private array $config)
    {
    }

    public static function new(): self
    {
        return new self([]);
    }

    /**
     * @param WebPushConfigShape $config
     */
    public static function fromArray(array $config): self
    {
        $headers = $config['headers'] ?? null;

        if (is_array($headers)) {
            $config['headers'] = self::ensureValidHeaders($headers);

            if ($config['headers'] === []) {
                unset($config['headers']);
            }
        }

        return new self($config);
    }

    public function withHighUrgency(): self
    {
        return $this->withUrgency(self::URGENCY_HIGH);
    }

    public function withNormalUrgency(): self
    {
        return $this->withUrgency(self::URGENCY_NORMAL);
    }

    public function withLowUrgency(): self
    {
        return $this->withUrgency(self::URGENCY_LOW);
    }

    public function withVeryLowUrgency(): self
    {
        return $this->withUrgency(self::URGENCY_VERY_LOW);
    }

    /**
     * @param self::URGENCY_* $urgency
     */
    public function withUrgency(string $urgency): self
    {
        $config = clone $this;

        $config->config['headers'] ??= [];
        $config->config['headers']['Urgency'] = $urgency;

        return $config;
    }

    /**
     * @return WebPushConfigShape
     */
    public function jsonSerialize(): array
    {
        // @phpstan-ignore notIdentical.alwaysTrue
        return array_filter($this->config, static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @param array<array-key, mixed> $headers
     *
     * @return WebPushHeadersShape
     */
    private static function ensureValidHeaders(array $headers): array
    {
        if (array_key_exists('TTL', $headers)) {
            $ttl = $headers['TTL'];

            if ($ttl === null) {
                unset($headers['TTL']);
            } elseif (is_int($ttl)) {
                if ($ttl <= 0) {
                    throw new InvalidArgument('The TTL in the WebPushConfig must be a positive int');
                }

                $headers['TTL'] = (string) $ttl;
            } elseif (is_string($ttl)) {
                if (preg_match('/^[1-9]\d*\z/', $ttl) !== 1) {
                    throw new InvalidArgument('The TTL in the WebPushConfig must be a positive int');
                }
            } else {
                throw new InvalidArgument('The TTL in the WebPushConfig must be a positive int');
            }
        }

        if (array_key_exists('Urgency', $headers) && !in_array($headers['Urgency'], self::VALID_URGENCIES, true)) {
            throw new InvalidArgument(sprintf(
                'The Urgency in the WebPushConfig header must be one of %s',
                implode(',', self::VALID_URGENCIES),
            ));
        }

        /** @var WebPushHeadersShape $headers */
        return $headers;
    }
}

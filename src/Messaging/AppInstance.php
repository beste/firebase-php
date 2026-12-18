<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Util\DT;
use SensitiveParameter;
use Throwable;

use function array_key_exists;
use function is_array;

/**
 * @see https://developers.google.com/instance-id/reference/server#results
 */
final readonly class AppInstance implements JsonSerializable
{
    /**
     * @param array<string, mixed> $rawData
     */
    private function __construct(
        private RegistrationToken $registrationToken,
        private TopicSubscriptions $topicSubscriptions,
        private array $rawData,
    ) {
    }

    /**
     * @internal
     *
     * @param array<string, mixed> $rawData
     */
    public static function fromRawData(#[SensitiveParameter] RegistrationToken $registrationToken, array $rawData): self
    {
        $subscriptions = [];
        $topics = [];

        if (array_key_exists('rel', $rawData)) {
            if (!is_array($rawData['rel'])) {
                throw new MessagingError('Unable to parse the response data: expected "rel" to be a JSON object');
            }

            if (array_key_exists('topics', $rawData['rel'])) {
                if (!is_array($rawData['rel']['topics'])) {
                    throw new MessagingError('Unable to parse the response data: expected "rel.topics" to be a JSON object');
                }

                $topics = $rawData['rel']['topics'];
            }
        }

        foreach ($topics as $topicName => $subscriptionInfo) {
            if (!is_array($subscriptionInfo)) {
                throw new MessagingError('Unable to parse the response data: expected topic subscription info to be a JSON object');
            }

            $topicNameString = (string) $topicName;

            if ($topicNameString === '') {
                throw new MessagingError('Unable to parse the response data: topic name cannot be empty');
            }

            try {
                $topic = Topic::fromValue($topicNameString);
                $addedAt = DT::toUTCDateTimeImmutable($subscriptionInfo['addDate'] ?? null);
            } catch (Throwable $e) {
                throw new MessagingError('Unable to parse the response data: '.$e->getMessage());
            }

            $subscriptions[] = new TopicSubscription($topic, $registrationToken, $addedAt);
        }

        return new self($registrationToken, new TopicSubscriptions(...$subscriptions), $rawData);
    }

    public function registrationToken(): RegistrationToken
    {
        return $this->registrationToken;
    }

    public function topicSubscriptions(): TopicSubscriptions
    {
        return $this->topicSubscriptions;
    }

    /**
     * @param Topic|non-empty-string $topic
     */
    public function isSubscribedToTopic(Topic|string $topic): bool
    {
        $topicValue = ($topic instanceof Topic ? $topic : Topic::fromValue($topic))->value();

        foreach ($this->topicSubscriptions as $subscription) {
            if ($subscription->topic()->value() === $topicValue) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rawData(): array
    {
        return $this->rawData;
    }

    public function jsonSerialize(): array
    {
        return $this->rawData;
    }
}

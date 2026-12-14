<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use JsonSerializable;
use Kreait\Firebase\Util\DT;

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
     * @param array{
     *     rel?: array{
     *         topics?: array<non-empty-string, array{
     *             addDate?: non-empty-string
     *         }>
     *     }, ...
     * } $rawData
     */
    public static function fromRawData(RegistrationToken $registrationToken, array $rawData): self
    {
        $subscriptions = [];

        foreach ($rawData['rel']['topics'] ?? [] as $topicName => $subscriptionInfo) {
            $topic = Topic::fromValue($topicName);
            $addedAt = DT::toUTCDateTimeImmutable($subscriptionInfo['addDate'] ?? null);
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

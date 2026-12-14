<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use GuzzleHttp\Promise\Utils;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Messaging\ApiClient;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\AppInstance;
use Kreait\Firebase\Messaging\AppInstanceApiClient;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Event\MessagesSent;
use Kreait\Firebase\Messaging\Message;
use Kreait\Firebase\Messaging\MessageData;
use Kreait\Firebase\Messaging\Messages;
use Kreait\Firebase\Messaging\MessageTarget;
use Kreait\Firebase\Messaging\MulticastSendReport;
use Kreait\Firebase\Messaging\Notification;
use Kreait\Firebase\Messaging\RawMessageFromArray;
use Kreait\Firebase\Messaging\RegistrationToken;
use Kreait\Firebase\Messaging\RegistrationTokens;
use Kreait\Firebase\Messaging\SendReport;
use Kreait\Firebase\Messaging\Topic;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * @internal
 *
 * @phpstan-import-type ApnsConfigShape from ApnsConfig
 * @phpstan-import-type NotificationShape from Notification
 */
final readonly class Messaging implements Contract\Messaging
{
    public function __construct(
        private ApiClient $messagingApi,
        private AppInstanceApiClient $appInstanceApi,
        private MessagingApiExceptionConverter $exceptionConverter,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
    }

    public function send(Message|array $message, bool $validateOnly = false): array
    {
        [$preparedMessage, $payload] = $this->prepareMessage($message);

        if (!$this->payloadHasTarget($payload)) {
            throw new InvalidArgument('The given message is missing a target');
        }

        $reports = $this->sendPrepared([[$preparedMessage, $payload]], $validateOnly)->getItems();
        $report = $reports[0] ?? null;

        if (!($report instanceof SendReport)) {
            return [];
        }

        $error = $report->error();

        if ($error instanceof MessagingException) {
            throw $error;
        }

        return $report->isSuccess() ? ($report->result() ?? []) : [];
    }

    public function sendMulticast(Message|array $message, RegistrationTokens|RegistrationToken|array|string $registrationTokens, bool $validateOnly = false): MulticastSendReport
    {
        $registrationTokens = RegistrationTokens::fromValue($registrationTokens);
        [, $basePayload] = $this->prepareMessage($message);
        // Validate UTF-8 in all tokens upfront so a malformed token aborts before dispatching any request
        Json::encode($registrationTokens->asStrings());

        unset(
            $basePayload[MessageTarget::CONDITION],
            $basePayload[MessageTarget::TOKEN],
            $basePayload[MessageTarget::TOPIC],
        );

        $prepared = [];

        foreach ($registrationTokens as $registrationToken) {
            $payload = $basePayload;
            $payload[MessageTarget::TOKEN] = $registrationToken->value();
            $prepared[] = [new RawMessageFromArray($payload), $payload];
        }

        return $this->sendPrepared($prepared, $validateOnly);
    }

    public function sendAll(array|Messages $messages, bool $validateOnly = false): MulticastSendReport
    {
        $prepared = [];

        foreach ($messages as $message) {
            $prepared[] = $this->prepareMessage($message);
        }

        return $this->sendPrepared($prepared, $validateOnly);
    }

    public function validate(Message|array $message): array
    {
        return $this->send($message, true);
    }

    public function validateRegistrationTokens(RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        $report = $this->sendMulticast(new RawMessageFromArray([]), $tokens, true);

        return [
            'valid' => $report->validTokens(),
            'unknown' => $report->unknownTokens(),
            'invalid' => $report->invalidTokens(),
        ];
    }

    public function subscribeToTopic(string|Topic $topic, RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        return $this->subscribeToTopics([$topic], $registrationTokenOrTokens);
    }

    public function subscribeToTopics(iterable $topics, RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $topicObjects = [];

        foreach ($topics as $topic) {
            $topicObjects[] = $topic instanceof Topic ? $topic : Topic::fromValue($topic);
        }

        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        return $this->appInstanceApi->subscribeToTopics($topicObjects, $tokens);
    }

    public function unsubscribeFromTopic(string|Topic $topic, RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        return $this->unsubscribeFromTopics([$topic], $registrationTokenOrTokens);
    }

    public function unsubscribeFromTopics(array $topics, RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $topics = array_map(
            static fn(Topic|string $topic): Topic => $topic instanceof Topic ? $topic : Topic::fromValue($topic),
            $topics,
        );

        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        return $this->appInstanceApi->unsubscribeFromTopics($topics, $tokens);
    }

    public function unsubscribeFromAllTopics(RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        $promises = [];

        foreach ($tokens as $token) {
            $promises[$token->value()] = $this->appInstanceApi
                ->getAppInstanceAsync($token)
                ->then(function (AppInstance $appInstance) use ($token): array {
                    $topics = [];

                    foreach ($appInstance->topicSubscriptions() as $subscription) {
                        $topics[] = $subscription->topic()->value();
                    }

                    return array_keys($this->unsubscribeFromTopics($topics, $token));
                })
                ->otherwise(static fn(Throwable $e): string => $e->getMessage())
            ;
        }

        $responses = Utils::settle($promises)->wait();

        $result = [];

        foreach ($responses as $token => $response) {
            $result[(string) $token] = $response['value'];
        }

        return $result;
    }

    public function getAppInstance(RegistrationToken|string $registrationToken): AppInstance
    {
        $token = $registrationToken instanceof RegistrationToken
            ? $registrationToken
            : RegistrationToken::fromValue($registrationToken);

        try {
            return $this->appInstanceApi->getAppInstance($token);
        } catch (NotFound $e) {
            throw NotFound::becauseTokenNotFound($token->value(), $e->errors());
        } catch (MessagingException $e) {
            // The token is invalid
            throw new InvalidArgument(
                message: "The registration token '{$token}' is invalid or not available",
                previous: $e
            );
        }
    }

    /**
     * @param list<array{0: Message, 1: array<mixed>}> $prepared
     */
    private function sendPrepared(array $prepared, bool $validateOnly): MulticastSendReport
    {
        $requests = (function () use ($prepared, $validateOnly) {
            foreach ($prepared as [$message]) {
                yield $this->messagingApi->createSendRequestForMessage($message, $validateOnly);
            }
        })();

        $sendReports = array_fill(0, count($prepared), null);

        $config = [
            'fulfilled' => function (ResponseInterface $response, int $index) use ($prepared, &$sendReports): void {
                [$message, $payload] = $prepared[$index];
                $json = Json::decode((string) $response->getBody(), true);

                $sendReports[$index] = SendReport::success($this->getTargetFromPayload($payload), $json, $message);
            },
            'rejected' => function (Throwable $reason, int $index) use ($prepared, &$sendReports): void {
                [$message, $payload] = $prepared[$index];
                $error = $this->exceptionConverter->convertException($reason);

                $sendReports[$index] = SendReport::failure($this->getTargetFromPayload($payload), $error, $message);
            },
        ];

        $this->messagingApi->pool($requests, $config)->wait();

        // Each index is filled by either the fulfilled or rejected callback above.
        assert(!in_array(null, $sendReports, true));

        $report = MulticastSendReport::withItems($sendReports);

        $this->eventDispatcher?->dispatch(new MessagesSent($report, $validateOnly));

        return $report;
    }

    /**
     * @param Message|array<non-empty-string, mixed> $message
     *
     * @throws InvalidArgumentException
     *
     * @return array{0: Message, 1: array<mixed>}
     */
    private function prepareMessage(Message|array $message): array
    {
        $messageObject = $message instanceof Message ? $message : new RawMessageFromArray($message);
        $payload = $messageObject instanceof CloudMessage
            ? $messageObject->jsonSerialize()
            : Json::decode(Json::encode($messageObject), true);

        if (is_array($payload['data'] ?? null)) {
            MessageData::fromArray($payload['data']);
        }

        /** @var NotificationShape|null $notificationData */
        $notificationData = is_array($payload['notification'] ?? null) ? $payload['notification'] : null;
        $notification = $notificationData !== null ? Notification::fromArray($notificationData) : null;

        /** @var ApnsConfigShape|null $apnsData */
        $apnsData = is_array($payload['apns'] ?? null) ? $payload['apns'] : null;
        $apnsConfig = $apnsData !== null ? ApnsConfig::fromArray($apnsData) : ApnsConfig::new();

        $isAlert = $notification instanceof Notification || $apnsConfig->isAlert();
        $hasData = (is_array($payload['data'] ?? null) && $payload['data'] !== []) || $apnsConfig->data() !== [];

        if (!$isAlert && !$hasData) {
            return [$messageObject, $payload];
        }

        $changed = false;

        if (!$apnsConfig->hasHeader('apns-push-type')) {
            $apnsConfig = $apnsConfig->withHeader('apns-push-type', $isAlert ? 'alert' : 'background');
            $changed = true;
        }

        if (!$isAlert) {
            $apnsConfig = $apnsConfig->withApsField('content-available', 1);
            $changed = true;
        }

        if ($changed) {
            $payload['apns'] = $apnsConfig->toArray();
            $messageObject = new RawMessageFromArray($payload);
        }

        return [$messageObject, $payload];
    }

    /**
     * @param array<mixed> $payload
     */
    private function payloadHasTarget(array $payload): bool
    {
        return array_key_exists(MessageTarget::CONDITION, $payload)
            || array_key_exists(MessageTarget::TOKEN, $payload)
            || array_key_exists(MessageTarget::TOPIC, $payload);
    }

    /**
     * @param array<mixed> $payload
     */
    private function getTargetFromPayload(array $payload): MessageTarget
    {
        foreach ([MessageTarget::CONDITION, MessageTarget::TOKEN, MessageTarget::TOPIC] as $type) {
            $value = $payload[$type] ?? null;

            if (is_string($value) && $value !== '') {
                return MessageTarget::with($type, $value);
            }
        }

        return MessageTarget::with(MessageTarget::UNKNOWN, 'unknown');
    }
}

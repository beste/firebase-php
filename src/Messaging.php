<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use GuzzleHttp\Promise\Utils;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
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
use Kreait\Firebase\Messaging\MessageSnapshot;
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
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_fill;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_unique;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function ksort;

/**
 * @internal
 *
 * @phpstan-import-type ApnsConfigShape from ApnsConfig
 * @phpstan-import-type NotificationShape from Notification
 * @phpstan-type PreparedMessage array{message: Message, payload: array<mixed>|stdClass}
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
        $prepared = $this->prepareMessage($message);

        if (!$this->payloadHasTarget((array) $prepared['payload'])) {
            throw new InvalidArgument('The given message is missing a target');
        }

        $reports = $this->sendPrepared([$prepared], $validateOnly)->getItems();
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
        $preparedPayload = $this->prepareMessage($message)['payload'];
        $basePayload = (array) $preparedPayload;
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
            $reportMessage = $preparedPayload instanceof stdClass
                ? new MessageSnapshot($payload)
                : new RawMessageFromArray($payload);
            $prepared[] = ['message' => $reportMessage, 'payload' => $payload];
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
        $report = $this->sendMulticast(new RawMessageFromArray([]), $registrationTokenOrTokens, true);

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
        $uniqueTokens = array_unique($tokens->values());
        $result = [];

        foreach (array_chunk($uniqueTokens, AppInstanceApiClient::MAX_CONCURRENT_REQUESTS) as $batch) {
            $promises = [];
            foreach ($batch as $token) {
                $promises[$token->value()] = $this->appInstanceApi->getAppInstanceAsync($token);
            }

            foreach (Utils::settle($promises)->wait() as $token => $response) {
                if ($response['state'] === 'rejected') {
                    $reason = $response['reason'];
                    $result[$token] = $reason instanceof Throwable ? $reason->getMessage() : 'UNKNOWN';

                    continue;
                }

                $result[$token] = $this->removeSubscriptions($response['value']);
            }
        }

        ksort($result);

        return $result;
    }

    /** @return list<string>|string */
    private function removeSubscriptions(AppInstance $instance): array|string
    {
        $token = $instance->registrationToken()->value();
        $topics = [];
        foreach ($instance->topicSubscriptions() as $subscription) {
            $topics[] = $subscription->topic();
        }

        $results = $this->unsubscribeFromTopics($topics, $token);
        foreach ($results as $topic => $result) {
            if (is_string($result)) {
                return $topic.': '.$result;
            }

            $status = $result[$token] ?? 'UNKNOWN';
            if ($status !== 'OK') {
                return $topic.': '.$status;
            }
        }

        return array_map(strval(...), array_keys($results));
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
        } catch (InvalidMessage $e) {
            // The token is invalid
            throw new InvalidArgument(
                message: "The registration token '{$token}' is invalid or not available",
                previous: $e
            );
        }
    }

    /**
     * @param list<PreparedMessage> $prepared
     */
    private function sendPrepared(array $prepared, bool $validateOnly): MulticastSendReport
    {
        $targets = [];
        foreach ($prepared as ['payload' => $payload]) {
            $targets[] = $this->getTargetFromPayload((array) $payload);
        }

        $requests = (function () use ($prepared, $validateOnly) {
            foreach ($prepared as $item) {
                yield $this->messagingApi->createSendRequestForMessage($item['payload'], $validateOnly);
            }
        })();

        $sendReports = array_fill(0, count($prepared), null);

        $config = [
            'fulfilled' => function (ResponseInterface $response, int $index) use ($prepared, $targets, $validateOnly, &$sendReports): void {
                $item = $prepared[$index];
                $message = $validateOnly ? $this->messageForReplay($item) : $item['message'];

                if ($response->getStatusCode() >= 400) {
                    $sendReports[$index] = SendReport::failure(
                        $targets[$index],
                        $this->exceptionConverter->convertResponse($response),
                        $this->messageForReplay($item),
                    );

                    return;
                }

                $body = (string) $response->getBody();

                try {
                    $decoded = Json::decode($body, false);
                } catch (UnexpectedValueException $e) {
                    $sendReports[$index] = SendReport::failure(
                        $targets[$index],
                        new MessagingError('Unable to parse the response data: '.$e->getMessage(), previous: $e),
                        $this->messageForReplay($item),
                    );

                    return;
                }

                if (!($decoded instanceof stdClass)) {
                    $sendReports[$index] = SendReport::failure(
                        $targets[$index],
                        new MessagingError('Unable to parse the response data: expected a JSON object'),
                        $this->messageForReplay($item),
                    );

                    return;
                }

                $sendReports[$index] = SendReport::success($targets[$index], Json::decode($body, true), $message);
            },
            'rejected' => function (Throwable $reason, int $index) use ($prepared, $targets, &$sendReports): void {
                $error = $this->exceptionConverter->convertException($reason);
                $retry = $this->messageForReplay($prepared[$index]);

                $sendReports[$index] = SendReport::failure($targets[$index], $error, $retry);
            },
        ];

        $this->messagingApi->pool($requests, $config)->wait();

        // Each index is filled by either the fulfilled or rejected callback above.
        assert(!in_array(null, $sendReports, true));

        $report = MulticastSendReport::withItems($sendReports);

        $this->eventDispatcher?->dispatch(new MessagesSent($report, $validateOnly));

        return $report;
    }

    /** @param PreparedMessage $item */
    private function messageForReplay(array $item): Message
    {
        // The original message can still contain references to caller-owned values.
        if ($item['message'] instanceof RawMessageFromArray || $item['message'] instanceof CloudMessage) {
            return new RawMessageFromArray((array) $item['payload']);
        }

        if ($item['payload'] instanceof stdClass && !($item['message'] instanceof MessageSnapshot)) {
            return new MessageSnapshot($item['payload']);
        }

        return $item['message'];
    }

    /**
     * @param Message|array<non-empty-string, mixed> $message
     *
     * @throws InvalidArgumentException
     *
     * @return PreparedMessage
     */
    private function prepareMessage(Message|array $message): array
    {
        $original = null;
        if (is_array($message)) {
            $payload = Json::decode(Json::encode($message), true);
            $message = new RawMessageFromArray($payload);
        } elseif ($message instanceof CloudMessage || $message instanceof RawMessageFromArray) {
            $payload = $message->jsonSerialize();
        } else {
            // Keep empty JSON objects in custom messages while validating the same snapshot as an array.
            $encoded = Json::encode($message);
            $payload = Json::decode($encoded, true);
            $original = Json::decode($encoded, false);
        }

        if (is_array($payload['data'] ?? null)) {
            MessageData::fromArray($payload['data']);
        }

        /** @var NotificationShape|null $notificationData */
        $notificationData = is_array($payload['notification'] ?? null) ? $payload['notification'] : null;
        $notification = $notificationData !== null ? Notification::fromArray($notificationData) : null;

        /** @var ApnsConfigShape|null $apnsData */
        $apnsData = is_array($payload['apns'] ?? null) ? $payload['apns'] : null;
        if (isset($apnsData['payload']['aps']) && !is_array($apnsData['payload']['aps'])) {
            throw new InvalidArgument('The apns.payload.aps field must be a JSON object.');
        }

        $apnsConfig = $apnsData !== null ? ApnsConfig::fromArray($apnsData) : ApnsConfig::new();

        $isAlert = $notification instanceof Notification || $apnsConfig->isAlert();
        $hasData = (is_array($payload['data'] ?? null) && $payload['data'] !== []) || $apnsConfig->data() !== [];

        $needsPushType = !$apnsConfig->hasHeader('apns-push-type') && ($isAlert || $hasData);
        $needsBackgroundUpdate = !$isAlert && $hasData;

        if (!$needsPushType && !$needsBackgroundUpdate) {
            return ['message' => $message, 'payload' => $original instanceof stdClass ? $original : $payload];
        }

        if ($original instanceof stdClass) {
            // Patch only the defaults so nested JSON objects keep their original shape.
            $apns = (array) ($original->apns ?? []);
            if ($needsPushType) {
                $apns['headers'] = (array) ($apns['headers'] ?? []);
                $apns['headers']['apns-push-type'] = $isAlert ? 'alert' : 'background';
            }

            if ($needsBackgroundUpdate) {
                $apns['payload'] = (array) ($apns['payload'] ?? []);
                $apns['payload']['aps'] = (array) ($apns['payload']['aps'] ?? []);
                $apns['payload']['aps']['content-available'] = 1;
            }

            $original->apns = $apns;

            return ['message' => new MessageSnapshot($original), 'payload' => $original];
        }

        if ($needsPushType) {
            $apnsConfig = $apnsConfig->withHeader('apns-push-type', $isAlert ? 'alert' : 'background');
        }

        if ($needsBackgroundUpdate) {
            $apnsConfig = $apnsConfig->withApsField('content-available', 1);
        }

        $payload['apns'] = $apnsConfig->toArray();

        return ['message' => new RawMessageFromArray($payload), 'payload' => $payload];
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

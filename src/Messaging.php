<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use GuzzleHttp\Exception\RequestException;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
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
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_key_exists;
use function array_map;
use function assert;
use function is_array;
use function is_string;
use function method_exists;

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

    public function send(#[SensitiveParameter] Message|array $message, bool $validateOnly = false): array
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

    public function sendMulticast(#[SensitiveParameter] Message|array $message, #[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokens, bool $validateOnly = false): MulticastSendReport
    {
        $registrationTokens = RegistrationTokens::fromValue($registrationTokens);
        $preparedPayload = $this->prepareMessage($message)['payload'];
        $basePayload = (array) $preparedPayload;
        // Validate UTF-8 in all tokens upfront so a malformed token aborts before dispatching any request
        Util::encodeJson($registrationTokens->asStrings());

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

    public function sendAll(#[SensitiveParameter] array|Messages $messages, bool $validateOnly = false): MulticastSendReport
    {
        $prepared = [];

        foreach ($messages as $message) {
            $prepared[] = $this->prepareMessage($message);
        }

        return $this->sendPrepared($prepared, $validateOnly);
    }

    public function validate(#[SensitiveParameter] Message|array $message): array
    {
        return $this->send($message, true);
    }

    public function validateRegistrationTokens(#[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $report = $this->sendMulticast(new RawMessageFromArray([]), $registrationTokenOrTokens, true);

        return [
            'valid' => $report->validTokens(),
            'unknown' => $report->unknownTokens(),
            'invalid' => $report->invalidTokens(),
        ];
    }

    public function subscribeToTopic(string|Topic $topic, #[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        return $this->subscribeToTopics([$topic], $registrationTokenOrTokens);
    }

    public function subscribeToTopics(iterable $topics, #[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $topicObjects = [];

        foreach ($topics as $topic) {
            $topicObjects[] = $topic instanceof Topic ? $topic : Topic::fromValue($topic);
        }

        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        return $this->appInstanceApi->subscribeToTopics($topicObjects, $tokens);
    }

    public function unsubscribeFromTopic(string|Topic $topic, #[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        return $this->unsubscribeFromTopics([$topic], $registrationTokenOrTokens);
    }

    public function unsubscribeFromTopics(array $topics, #[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        $topics = array_map(
            static fn(Topic|string $topic): Topic => $topic instanceof Topic ? $topic : Topic::fromValue($topic),
            $topics,
        );

        $tokens = RegistrationTokens::fromValue($registrationTokenOrTokens);

        return $this->appInstanceApi->unsubscribeFromTopics($topics, $tokens);
    }

    public function unsubscribeFromAllTopics(#[SensitiveParameter] RegistrationTokens|RegistrationToken|array|string $registrationTokenOrTokens): array
    {
        return $this->appInstanceApi->unsubscribeFromAllTopics(RegistrationTokens::fromValue($registrationTokenOrTokens));
    }

    public function getAppInstance(#[SensitiveParameter] RegistrationToken|string $registrationToken): AppInstance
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
    private function sendPrepared(#[SensitiveParameter] array $prepared, bool $validateOnly): MulticastSendReport
    {
        $targets = [];
        foreach ($prepared as $index => $item) {
            $payloadArray = (array) $item['payload'];

            if (array_key_exists(MessageTarget::TOPIC, $payloadArray)) {
                $topicValue = $payloadArray[MessageTarget::TOPIC];

                if (!is_string($topicValue)) {
                    throw new InvalidArgument('The topic name must be a string.');
                }

                if ($topicValue === '') {
                    throw new InvalidArgument('The topic name cannot be empty');
                }

                $normalizedTopic = Topic::fromValue($topicValue)->value();

                if ($normalizedTopic !== $topicValue) {
                    $payloadArray[MessageTarget::TOPIC] = $normalizedTopic;

                    if ($item['payload'] instanceof stdClass) {
                        $payloadObject = clone $item['payload'];
                        $payloadObject->topic = $normalizedTopic;
                        $item['payload'] = $payloadObject;
                        $item['message'] = new MessageSnapshot($payloadObject);
                    } else {
                        $item['payload'] = $payloadArray;
                        $item['message'] = new RawMessageFromArray($payloadArray);
                    }

                    $prepared[$index] = $item;
                }
            }

            $targets[] = $this->getTargetFromPayload($payloadArray);
        }

        $requests = (function () use ($prepared, $validateOnly) {
            foreach ($prepared as $item) {
                yield $this->messagingApi->createSendRequestForMessage($item['payload'], $validateOnly);
            }
        })();

        /** @var array<int, array{response: ResponseInterface}|array{reason: Throwable}> $outcomes */
        $outcomes = [];

        $config = [
            'fulfilled' => static function (#[SensitiveParameter] ResponseInterface $response, int $index) use (&$outcomes): void {
                $outcomes[$index] = ['response' => $response];
            },
            'rejected' => static function (#[SensitiveParameter] Throwable $reason, int $index) use (&$outcomes): void {
                $outcomes[$index] = ['reason' => $reason];
            },
        ];

        $this->messagingApi->pool($requests, $config)->wait();

        $sendReports = [];
        foreach ($prepared as $index => $item) {
            assert(array_key_exists($index, $outcomes));
            $outcome = $outcomes[$index];

            if (array_key_exists('reason', $outcome)) {
                $sendReports[$index] = SendReport::failure(
                    $targets[$index],
                    $this->convertTransportFailure($outcome['reason']),
                    $this->messageForReplay($item),
                );

                continue;
            }

            $response = $outcome['response'];
            $message = $validateOnly ? $this->messageForReplay($item) : $item['message'];

            $status = $response->getStatusCode();
            if ($status >= 400) {
                $sendReports[$index] = SendReport::failure(
                    $targets[$index],
                    $this->exceptionConverter->convertResponse($response),
                    $this->messageForReplay($item),
                );

                continue;
            }

            if ($status < 200 || $status >= 300) {
                $sendReports[$index] = SendReport::failure(
                    $targets[$index],
                    new MessagingError("Unexpected HTTP {$status} response from the API."),
                    $this->messageForReplay($item),
                );

                continue;
            }

            $body = (string) $response->getBody();

            try {
                $decoded = Json::decode($body, false);
            } catch (UnexpectedValueException $e) {
                $sendReports[$index] = SendReport::failure(
                    $targets[$index],
                    new MessagingError('Unable to parse the response data: '.$e->getMessage()),
                    $this->messageForReplay($item),
                );

                continue;
            }

            if (!($decoded instanceof stdClass)) {
                $sendReports[$index] = SendReport::failure(
                    $targets[$index],
                    new MessagingError('Unable to parse the response data: expected a JSON object'),
                    $this->messageForReplay($item),
                );

                continue;
            }

            $sendReports[$index] = SendReport::success($targets[$index], Util::objectToArray($decoded), $message);
        }

        $report = MulticastSendReport::withItems($sendReports);

        $this->eventDispatcher?->dispatch(new MessagesSent($report, $validateOnly));

        return $report;
    }

    private function convertTransportFailure(#[SensitiveParameter] Throwable $reason): MessagingException
    {
        if ($reason instanceof RequestException) {
            $response = method_exists($reason, 'getResponse') ? $reason->getResponse() : null;

            if ($response instanceof ResponseInterface) {
                if ($response->getStatusCode() >= 400) {
                    return $this->exceptionConverter->convertResponse($response);
                }

                return new MessagingError("Unexpected HTTP {$response->getStatusCode()} response from the API.");
            }

            return new MessagingError($reason->getMessage());
        }

        if ($reason instanceof NetworkExceptionInterface) {
            return new ApiConnectionFailed('Unable to connect to the API: '.$reason->getMessage());
        }

        return new MessagingError($reason->getMessage());
    }

    /** @param PreparedMessage $item */
    private function messageForReplay(#[SensitiveParameter] array $item): Message
    {
        // The original message can still contain references to caller-owned values.
        if ($item['message'] instanceof MessageSnapshot) {
            return $item['message'];
        }

        if ($item['payload'] instanceof stdClass) {
            return new MessageSnapshot($item['payload']);
        }

        return new RawMessageFromArray($item['payload']);
    }

    /**
     * Converts a message into a frozen payload, validates its data, notification, and APNs
     * fields, and fills in required APNs defaults (`apns-push-type` and `content-available`).
     *
     * @param Message|array<non-empty-string, mixed> $message
     *
     * @throws InvalidArgumentException
     *
     * @return PreparedMessage
     */
    private function prepareMessage(#[SensitiveParameter] Message|array $message): array
    {
        ['message' => $message, 'payload' => $payload, 'object' => $objectPayload] = $this->snapshotMessage($message);

        $messageData = is_array($payload['data'] ?? null) ? MessageData::fromArray($payload['data']) : null;

        /** @var NotificationShape|null $notificationData */
        $notificationData = is_array($payload['notification'] ?? null) ? $payload['notification'] : null;
        $notification = $notificationData !== null ? Notification::fromArray($notificationData) : null;

        /** @var ApnsConfigShape|null $apnsData */
        $apnsData = is_array($payload['apns'] ?? null) ? $payload['apns'] : null;
        if (isset($apnsData['payload']['aps']) && !is_array($apnsData['payload']['aps'])) {
            throw new InvalidArgument('The apns.payload.aps field must be a JSON object.');
        }

        $apnsConfig = $apnsData !== null ? ApnsConfig::fromArray($apnsData) : ApnsConfig::new();

        return $this->applyApnsDefaults(
            $message,
            $payload,
            $objectPayload,
            $messageData,
            $notification,
            $apnsConfig,
        );
    }

    /**
     * Adds missing `apns-push-type` and `content-available` defaults required by APNs
     * for alert and background data messages.
     *
     * @param array<mixed> $payload
     *
     * @return PreparedMessage
     */
    private function applyApnsDefaults(
        #[SensitiveParameter]
        Message $message,
        #[SensitiveParameter]
        array $payload,
        #[SensitiveParameter]
        ?stdClass $objectPayload,
        ?MessageData $messageData,
        ?Notification $notification,
        ApnsConfig $apnsConfig,
    ): array {
        $isAlert = $notification instanceof Notification || $apnsConfig->isAlert();
        $hasData = ($messageData instanceof MessageData && $messageData->toArray() !== []) || $apnsConfig->data() !== [];

        $needsPushType = !$apnsConfig->hasHeader('apns-push-type') && ($isAlert || $hasData);
        $needsBackgroundUpdate = !$isAlert && $hasData;

        if (!$needsPushType && !$needsBackgroundUpdate) {
            return ['message' => $message, 'payload' => $objectPayload ?? $payload];
        }

        if ($objectPayload instanceof stdClass) {
            // Patch only the defaults so nested JSON objects keep their original shape.
            $apns = (array) ($objectPayload->apns ?? []);
            if ($needsPushType) {
                $apns['headers'] = (array) ($apns['headers'] ?? []);
                $apns['headers']['apns-push-type'] = $isAlert ? 'alert' : 'background';
            }

            if ($needsBackgroundUpdate) {
                $apns['payload'] = (array) ($apns['payload'] ?? []);
                $apns['payload']['aps'] = (array) ($apns['payload']['aps'] ?? []);
                $apns['payload']['aps']['content-available'] = 1;
            }

            $objectPayload->apns = $apns;

            return ['message' => new MessageSnapshot($objectPayload), 'payload' => $objectPayload];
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
     * Freezes a message into plain data so validation, the HTTP request, and retries see the
     * exact same payload even if the caller mutates the original array or custom Message.
     *
     * Custom messages are JSON-encoded once so jsonSerialize() runs once: decoded as an array
     * to validate nested fields, and as stdClass to keep empty `{}` and numeric-key `{"0": ...}`
     * JSON objects from turning into JSON arrays when re-encoded.
     *
     * @param Message|array<non-empty-string, mixed> $message
     *
     * @return array{message: Message, payload: array<mixed>, object: ?stdClass}
     */
    private function snapshotMessage(#[SensitiveParameter] Message|array $message): array
    {
        if (is_array($message)) {
            // Round-trip through JSON to fail fast on unencodable values and flatten nested objects into arrays.
            $payload = Util::decodeJson(Util::encodeJson($message));

            return ['message' => new RawMessageFromArray($payload), 'payload' => $payload, 'object' => null];
        }

        if ($message instanceof CloudMessage || $message instanceof RawMessageFromArray) {
            return ['message' => $message, 'payload' => $message->jsonSerialize(), 'object' => null];
        }

        $encoded = Util::encodeJson($message);
        $payload = Util::decodeJson($encoded);

        if (!is_array($payload)) {
            throw new InvalidArgument('The message must serialize to a JSON object.');
        }

        $decoded = null;
        try {
            $decoded = Util::decodeJson($encoded, false);
        } catch (UnexpectedValueException) {
            // PHP rejects object keys starting with "\0" when decoding into stdClass; fall back to the array payload.
        }

        return [
            'message' => $message,
            'payload' => $payload,
            'object' => $decoded instanceof stdClass ? $decoded : null,
        ];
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
    private function getTargetFromPayload(#[SensitiveParameter] array $payload): MessageTarget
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

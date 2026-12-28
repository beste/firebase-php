<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Util;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_chunk;
use function array_key_exists;
use function array_unique;
use function array_values;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function method_exists;
use function preg_match;
use function preg_replace_callback;
use function property_exists;
use function rawurlencode;
use function strtolower;
use function strtr;
use function trim;

/**
 * @internal
 */
final readonly class AppInstanceApiClient
{
    public const int MAX_CONCURRENT_REQUESTS = 25;

    public function __construct(
        private ClientInterface $client,
        private MessagingApiExceptionConverter $errorHandler,
    ) {
    }

    /**
     * @see https://developers.google.com/instance-id/reference/server#manage_relationship_maps_for_multiple_app_instances
     *
     * @param list<Topic> $topics
     *
     * @return array<string, array<string, string>|string>
     */
    public function subscribeToTopics(array $topics, #[SensitiveParameter] RegistrationTokens $tokens): array
    {
        return $this->updateTopicSubscriptions('/iid/v1:batchAdd', $topics, $tokens);
    }

    /**
     * @param array<Topic> $topics
     *
     * @return array<string, array<string, string>|string>
     */
    public function unsubscribeFromTopics(array $topics, #[SensitiveParameter] RegistrationTokens $tokens): array
    {
        return $this->updateTopicSubscriptions('/iid/v1:batchRemove', $topics, $tokens);
    }

    /**
     * @return array<string, list<string>|string>
     */
    public function unsubscribeFromAllTopics(#[SensitiveParameter] RegistrationTokens $tokens): array
    {
        $uniqueTokens = array_unique($tokens->values());
        $result = [];

        foreach (array_chunk($uniqueTokens, self::MAX_CONCURRENT_REQUESTS) as $batch) {
            $promises = [];
            foreach ($batch as $token) {
                $promises[$token->value()] = $this->getAppInstanceAsync($token);
            }

            /** @var list<array{token: non-empty-string, topics: list<non-empty-string>}> $topicsForToken */
            $topicsForToken = [];

            /** @var array<string, array{topic: non-empty-string, tokens: list<non-empty-string>}> $tokensByTopic */
            $tokensByTopic = [];

            foreach (Utils::settle($promises)->wait() as $token => $response) {
                $token = (string) $token;

                if ($response['state'] === 'rejected') {
                    $reason = $response['reason'];
                    $result[$token] = $reason instanceof Throwable ? $reason->getMessage() : 'UNKNOWN';

                    continue;
                }

                /** @var AppInstance $instance */
                $instance = $response['value'];
                $tokenValue = $instance->registrationToken()->value();
                $topicNames = [];

                foreach ($instance->topicSubscriptions() as $subscription) {
                    $topicName = $subscription->topic()->value();
                    $topicNames[$topicName] = $topicName;
                }

                if ($topicNames === []) {
                    $result[$tokenValue] = [];

                    continue;
                }

                ksort($topicNames);
                $sortedTopicNames = array_values($topicNames);
                $topicsForToken[] = ['token' => $tokenValue, 'topics' => $sortedTopicNames];

                foreach ($sortedTopicNames as $topicName) {
                    $tokensByTopic[$topicName] ??= ['topic' => $topicName, 'tokens' => []];
                    $tokensByTopic[$topicName]['tokens'][] = $tokenValue;
                }
            }

            if ($tokensByTopic === []) {
                continue;
            }

            $removalResults = [];
            foreach (array_chunk($tokensByTopic, self::MAX_CONCURRENT_REQUESTS) as $topicBatch) {
                foreach ($this->updateTopicBatch('/iid/v1:batchRemove', $topicBatch) as $topicName => $topicResponse) {
                    if (isset($tokensByTopic[$topicName])) {
                        $topicResponse = $this->redactBatchTokens($topicResponse, $tokensByTopic[$topicName]['tokens']);
                    }

                    $removalResults[$topicName] = $topicResponse;
                }
            }

            foreach ($topicsForToken as $entry) {
                $result[$entry['token']] = $this->collectTokenUnsubscribeResult($entry['token'], $entry['topics'], $removalResults);
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @param array<string, string>|string $topicResponse
     * @param list<non-empty-string> $batchTokens
     *
     * @return array<string, string>|string
     */
    private function redactBatchTokens(
        #[SensitiveParameter]
        array|string $topicResponse,
        #[SensitiveParameter]
        array $batchTokens,
    ): array|string {
        $replacements = $this->tokenRedactionMap($batchTokens);

        if (is_string($topicResponse)) {
            return strtr($topicResponse, $replacements);
        }

        foreach ($topicResponse as $token => $status) {
            if ($status !== 'OK') {
                $topicResponse[$token] = strtr($status, $replacements);
            }
        }

        return $topicResponse;
    }

    /**
     * @param list<non-empty-string> $tokens
     *
     * @return array<non-empty-string, string>
     */
    private function tokenRedactionMap(#[SensitiveParameter] array $tokens): array
    {
        $replacements = [];
        foreach ($tokens as $token) {
            $encoded = rawurlencode($token);
            $encodedLower = (string) preg_replace_callback(
                '/%[0-9A-F]{2}/',
                static fn(array $match): string => strtolower($match[0]),
                $encoded,
            );

            $replacements[$token] = '[REDACTED]';
            $replacements[$encoded] = '[REDACTED]';
            if ($encodedLower !== '') {
                $replacements[$encodedLower] = '[REDACTED]';
            }
        }

        return $replacements;
    }

    /**
     * @param non-empty-string $tokenValue
     * @param list<non-empty-string> $topicNames
     * @param array<string, array<string, string>|string> $removalResults
     *
     * @return list<string>|string
     */
    private function collectTokenUnsubscribeResult(
        #[SensitiveParameter]
        string $tokenValue,
        array $topicNames,
        #[SensitiveParameter]
        array $removalResults,
    ): array|string {
        foreach ($topicNames as $topicName) {
            $topicResult = $removalResults[$topicName] ?? 'UNKNOWN';
            if (is_string($topicResult)) {
                return $topicName.': '.$topicResult;
            }

            $status = $topicResult[$tokenValue] ?? 'UNKNOWN';
            if ($status !== 'OK') {
                return $topicName.': '.$status;
            }
        }

        return $topicNames;
    }

    /**
     * @param array<Topic> $topics
     *
     * @return array<string, array<string, string>|string>
     */
    private function updateTopicSubscriptions(string $endpoint, array $topics, #[SensitiveParameter] RegistrationTokens $tokens): array
    {
        $tokenStrings = $tokens->asStrings();
        $uniqueTopics = [];
        foreach ($topics as $topic) {
            $topicName = $topic->value();
            $uniqueTopics[$topicName] = ['topic' => $topicName, 'tokens' => $tokenStrings];
        }

        $result = [];
        foreach (array_chunk($uniqueTopics, self::MAX_CONCURRENT_REQUESTS) as $batch) {
            foreach ($this->updateTopicBatch($endpoint, $batch) as $name => $response) {
                $result[$name] = $response;
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @param list<array{topic: non-empty-string, tokens: list<non-empty-string>}> $batch
     *
     * @return array<string, array<string, string>|string>
     */
    private function updateTopicBatch(string $endpoint, #[SensitiveParameter] array $batch): array
    {
        $promises = [];
        $tokensByTopic = [];
        foreach ($batch as $entry) {
            $topicName = $entry['topic'];
            $tokensByTopic[$topicName] = $entry['tokens'];

            $promises[$topicName] = $this->client
                ->requestAsync('POST', $endpoint, [
                    'http_errors' => false,
                    'allow_redirects' => false,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => Util::encodeJson([
                        'to' => '/topics/'.$topicName,
                        'registration_tokens' => $entry['tokens'],
                    ]),
                ])
                ->then(function (#[SensitiveParameter] ResponseInterface $response): mixed {
                    $status = $response->getStatusCode();
                    if ($status >= 400) {
                        $error = $this->errorHandler->convertResponse($response);

                        if (trim($error->getMessage()) !== '') {
                            throw $error;
                        }

                        $reasonPhrase = trim($response->getReasonPhrase());

                        throw new MessagingError(
                            $reasonPhrase !== '' ? "HTTP {$status} {$reasonPhrase}" : "HTTP {$status}",
                        );
                    }

                    if ($status < 200 || $status >= 300) {
                        throw new MessagingError("Unexpected HTTP {$status} response from the API.");
                    }

                    return Json::decode((string) $response->getBody(), false);
                })
            ;
        }

        $responses = Utils::settle($promises)->wait();
        $result = [];
        foreach ($responses as $topicKey => $response) {
            $topicName = (string) $topicKey;

            if ($response['state'] === 'rejected') {
                $reason = $response['reason'];
                $result[$topicName] = $reason instanceof Throwable ? $reason->getMessage() : 'UNKNOWN';

                continue;
            }

            $value = $response['value'];
            $results = $value instanceof stdClass && property_exists($value, 'results') && is_array($value->results)
                ? $value->results
                : null;

            if ($results === null) {
                $result[$topicName] = 'Invalid response from Instance ID API';

                continue;
            }

            $topicResults = [];

            foreach ($tokensByTopic[$topicKey] as $index => $token) {
                if (!array_key_exists($index, $results) || !($results[$index] instanceof stdClass)) {
                    $topicResults[$token] = 'UNKNOWN';

                    continue;
                }

                $fields = get_object_vars($results[$index]);
                $error = $fields['error'] ?? null;

                $topicResults[$token] = match (true) {
                    $fields === [] => 'OK',
                    is_string($error) && $error !== '' && $error !== 'OK' => $error,
                    default => 'UNKNOWN',
                };
            }

            $result[$topicName] = $topicResults;
        }

        return $result;
    }

    public function getAppInstanceAsync(#[SensitiveParameter] RegistrationToken $registrationToken): PromiseInterface
    {
        try {
            $this->assertValidRegistrationToken($registrationToken);
        } catch (InvalidArgument $e) {
            return Create::rejectionFor($e);
        }

        $raw = $this->client->requestAsync('GET', '/iid/'.$registrationToken->value().'?details=true', [
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $result = new Promise(
            static function () use ($raw): void {
                $raw->wait(false);
                Utils::queue()->run();
            },
            static function () use ($raw): void {
                $raw->cancel();
            },
        );

        $raw->then(
            function (#[SensitiveParameter] ResponseInterface $response) use ($result, $registrationToken): void {
                $status = $response->getStatusCode();
                if ($status >= 400) {
                    Utils::queue()->add(function () use ($result, $response, $registrationToken): void {
                        if ($result->getState() !== PromiseInterface::PENDING) {
                            return;
                        }

                        try {
                            $error = $this->errorHandler->convertResponse($response);
                        } catch (Throwable $e) {
                            $error = $this->convertAppInstanceException($e, $registrationToken);
                        }

                        $result->reject($error);
                    });

                    return;
                }

                if ($status < 200 || $status >= 300) {
                    Utils::queue()->add(static function () use ($result, $status): void {
                        if ($result->getState() === PromiseInterface::PENDING) {
                            $result->reject(new MessagingError("Unexpected HTTP {$status} response from the API."));
                        }
                    });

                    return;
                }

                try {
                    $instance = $this->parseAppInstanceResponse($registrationToken, $response);
                } catch (MessagingError $e) {
                    $message = $e->getMessage();
                    $code = $e->getCode();
                    Utils::queue()->add(static function () use ($result, $message, $code): void {
                        if ($result->getState() === PromiseInterface::PENDING) {
                            $result->reject(new MessagingError($message, $code));
                        }
                    });

                    return;
                } catch (Throwable $e) {
                    $factory = $this->deferredAppInstanceExceptionFactory($e, $registrationToken);
                    Utils::queue()->add(static function () use ($result, $factory): void {
                        if ($result->getState() === PromiseInterface::PENDING) {
                            $result->reject($factory());
                        }
                    });

                    return;
                }

                if ($result->getState() === PromiseInterface::PENDING) {
                    $result->resolve($instance);
                }
            },
            function (#[SensitiveParameter] Throwable $e) use ($result, $registrationToken): void {
                $factory = $this->deferredAppInstanceExceptionFactory($e, $registrationToken);
                Utils::queue()->add(static function () use ($result, $factory): void {
                    if ($result->getState() === PromiseInterface::PENDING) {
                        $result->reject($factory());
                    }
                });
            },
        );

        return $result;
    }

    /**
     * @throws MessagingException
     */
    public function getAppInstance(#[SensitiveParameter] RegistrationToken $registrationToken): AppInstance
    {
        $this->assertValidRegistrationToken($registrationToken);

        try {
            $response = $this->client->request('GET', '/iid/'.$registrationToken->value().'?details=true', [
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (Throwable $e) {
            throw $this->convertAppInstanceException($e, $registrationToken);
        }

        try {
            return $this->parseAppInstanceResponse($registrationToken, $response);
        } catch (MessagingException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->convertAppInstanceException($e, $registrationToken);
        }
    }

    /**
     * Builds a zero-argument factory so the exception is instantiated after Guzzle's
     * promise callback (which retains the raw rejection reason in its frame) has returned.
     *
     * @return callable(): MessagingException
     */
    private function deferredAppInstanceExceptionFactory(#[SensitiveParameter] Throwable $e, #[SensitiveParameter] RegistrationToken $registrationToken): callable
    {
        if ($e instanceof MessagingException) {
            return static fn(): MessagingException => $e;
        }

        if ($e instanceof RequestException) {
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

            if ($response instanceof ResponseInterface && $response->getStatusCode() >= 400) {
                return function () use ($response, $registrationToken): MessagingException {
                    try {
                        return $this->errorHandler->convertResponse($response);
                    } catch (Throwable $conversionError) {
                        return $this->convertAppInstanceException($conversionError, $registrationToken);
                    }
                };
            }
        }

        $message = strtr($e->getMessage(), $this->tokenRedactionMap([$registrationToken->value()]));

        if ($e instanceof NetworkExceptionInterface) {
            return static fn(): MessagingException => new ApiConnectionFailed('Unable to connect to the API: '.$message);
        }

        return static fn(): MessagingException => new MessagingError($message);
    }

    private function convertAppInstanceException(#[SensitiveParameter] Throwable $e, #[SensitiveParameter] RegistrationToken $registrationToken): MessagingException
    {
        return ($this->deferredAppInstanceExceptionFactory($e, $registrationToken))();
    }

    private function parseAppInstanceResponse(#[SensitiveParameter] RegistrationToken $registrationToken, #[SensitiveParameter] ResponseInterface $response): AppInstance
    {
        $status = $response->getStatusCode();
        if ($status >= 400) {
            throw $this->errorHandler->convertResponse($response);
        }

        if ($status < 200 || $status >= 300) {
            throw new MessagingError("Unexpected HTTP {$status} response from the API.");
        }

        $body = (string) $response->getBody();

        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw new MessagingError('Unable to parse the response data: '.$e->getMessage());
        }

        if (!($decoded instanceof stdClass)) {
            throw new MessagingError('Unable to parse the response data: expected a JSON object');
        }

        if (property_exists($decoded, 'rel')) {
            if (!($decoded->rel instanceof stdClass)) {
                throw new MessagingError('Unable to parse the response data: expected "rel" to be a JSON object');
            }

            if (property_exists($decoded->rel, 'topics')) {
                if (!($decoded->rel->topics instanceof stdClass)) {
                    throw new MessagingError('Unable to parse the response data: expected "rel.topics" to be a JSON object');
                }

                foreach (get_object_vars($decoded->rel->topics) as $subscriptionInfo) {
                    if (!($subscriptionInfo instanceof stdClass)) {
                        throw new MessagingError('Unable to parse the response data: expected topic subscription info to be a JSON object');
                    }
                }
            }
        }

        /** @var array<string, mixed> $rawData */
        $rawData = Util::objectToArray($decoded);

        return AppInstance::fromRawData($registrationToken, $rawData);
    }

    /**
     * @throws InvalidArgument
     */
    private function assertValidRegistrationToken(#[SensitiveParameter] RegistrationToken $registrationToken): void
    {
        $value = $registrationToken->value();

        if (in_array($value, ['.', '..'], true) || preg_match('/^[A-Za-z0-9:._-]+$/D', $value) !== 1) {
            throw new InvalidArgument('Invalid registration token.');
        }
    }
}

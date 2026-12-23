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
use function array_keys;
use function array_map;
use function array_unique;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function method_exists;
use function preg_match;
use function property_exists;
use function rawurlencode;
use function str_replace;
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
    public function subscribeToTopics(array $topics, RegistrationTokens $tokens): array
    {
        return $this->updateTopicSubscriptions('/iid/v1:batchAdd', $topics, $tokens);
    }

    /**
     * @param array<Topic> $topics
     *
     * @return array<string, array<string, string>|string>
     */
    public function unsubscribeFromTopics(array $topics, RegistrationTokens $tokens): array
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
    private function removeSubscriptions(#[SensitiveParameter] AppInstance $instance): array|string
    {
        $token = $instance->registrationToken();
        $tokenValue = $token->value();
        $topics = [];
        foreach ($instance->topicSubscriptions() as $subscription) {
            $topics[] = $subscription->topic();
        }

        $results = $this->unsubscribeFromTopics($topics, new RegistrationTokens($token));
        foreach ($results as $topic => $result) {
            if (is_string($result)) {
                return $topic.': '.$result;
            }

            $status = $result[$tokenValue] ?? 'UNKNOWN';
            if ($status !== 'OK') {
                return $topic.': '.$status;
            }
        }

        return array_map(strval(...), array_keys($results));
    }

    /**
     * @param array<Topic> $topics
     *
     * @return array<string, array<string, string>|string>
     */
    private function updateTopicSubscriptions(string $endpoint, array $topics, RegistrationTokens $tokens): array
    {
        $uniqueTopics = [];
        foreach ($topics as $topic) {
            $uniqueTopics[$topic->value()] = $topic;
        }

        $tokenStrings = $tokens->asStrings();
        $result = [];
        foreach (array_chunk($uniqueTopics, self::MAX_CONCURRENT_REQUESTS) as $batch) {
            foreach ($this->updateTopicBatch($endpoint, $batch, $tokenStrings) as $name => $response) {
                $result[$name] = $response;
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @param array<Topic> $batch
     * @param list<non-empty-string> $tokenStrings
     * @return array<string, array<string, string>|string>
     */
    private function updateTopicBatch(string $endpoint, array $batch, #[SensitiveParameter] array $tokenStrings): array
    {
        $promises = [];
        foreach ($batch as $topic) {
            $topicName = $topic->value();

            $promises[$topicName] = $this->client
                ->requestAsync('POST', $endpoint, [
                    'http_errors' => false,
                    'json' => [
                        'to' => '/topics/'.$topicName,
                        'registration_tokens' => $tokenStrings,
                    ],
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
        foreach ($responses as $topicName => $response) {
            $topicName = (string) $topicName;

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

            foreach ($tokenStrings as $index => $token) {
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

        $raw = $this->client->requestAsync('GET', '/iid/'.$registrationToken->value().'?details=true', ['http_errors' => false]);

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
            $response = $this->client->request('GET', '/iid/'.$registrationToken->value().'?details=true', ['http_errors' => false]);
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
                return fn(): MessagingException => $this->errorHandler->convertResponse($response);
            }
        }

        $token = $registrationToken->value();
        $message = str_replace([$token, rawurlencode($token)], '[REDACTED]', $e->getMessage());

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

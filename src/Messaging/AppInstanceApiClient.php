<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;

use function array_chunk;
use function array_key_exists;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function preg_match;
use function property_exists;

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
    private function updateTopicBatch(string $endpoint, array $batch, array $tokenStrings): array
    {
        $promises = [];
        foreach ($batch as $topic) {
            $topicName = $topic->value();

            $promises[$topicName] = $this->client
                ->requestAsync('POST', $endpoint, [
                    'http_errors' => true,
                    'json' => [
                        'to' => '/topics/'.$topicName,
                        'registration_tokens' => $tokenStrings,
                    ],
                ])
                ->then(function (ResponseInterface $response): mixed {
                    if ($response->getStatusCode() >= 400) {
                        throw $this->errorHandler->convertResponse($response);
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

    public function getAppInstanceAsync(RegistrationToken $registrationToken): PromiseInterface
    {
        try {
            $this->assertValidRegistrationToken($registrationToken);
        } catch (InvalidArgument $e) {
            return Create::rejectionFor($e);
        }

        return $this->client
            ->requestAsync('GET', '/iid/'.$registrationToken->value().'?details=true', ['http_errors' => true])
            ->then(fn(ResponseInterface $response): AppInstance => $this->parseAppInstanceResponse($registrationToken, $response))
            ->otherwise(fn(Throwable $e): PromiseInterface => Create::rejectionFor(
                $e instanceof MessagingException ? $e : $this->errorHandler->convertException($e),
            ))
        ;
    }

    /**
     * @throws MessagingException
     */
    public function getAppInstance(RegistrationToken $registrationToken): AppInstance
    {
        $this->assertValidRegistrationToken($registrationToken);

        try {
            $response = $this->client->request('GET', '/iid/'.$registrationToken->value().'?details=true', ['http_errors' => true]);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        try {
            return $this->parseAppInstanceResponse($registrationToken, $response);
        } catch (MessagingException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }
    }

    private function parseAppInstanceResponse(RegistrationToken $registrationToken, ResponseInterface $response): AppInstance
    {
        if ($response->getStatusCode() >= 400) {
            throw $this->errorHandler->convertResponse($response);
        }

        $body = (string) $response->getBody();
        $decoded = Json::decode($body, false);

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

        return AppInstance::fromRawData($registrationToken, Json::decode($body, true));
    }

    /**
     * @throws InvalidArgument
     */
    private function assertValidRegistrationToken(RegistrationToken $registrationToken): void
    {
        $value = $registrationToken->value();

        if (in_array($value, ['.', '..'], true) || preg_match('/^[A-Za-z0-9:._-]+$/', $value) !== 1) {
            throw new InvalidArgument('Invalid registration token.');
        }
    }
}

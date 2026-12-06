<?php

declare(strict_types=1);

namespace Kreait\Firebase\Messaging;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\MessagingException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function in_array;
use function preg_match;

/**
 * @internal
 */
final readonly class AppInstanceApiClient
{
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
     * @return array<string, array<string, string>>
     */
    public function subscribeToTopics(array $topics, RegistrationTokens $tokens): array
    {
        $promises = [];
        $tokenStrings = $tokens->asStrings();

        foreach ($topics as $topic) {
            $topicName = $topic->value();

            $promises[$topicName] = $this->client
                ->requestAsync('POST', '/iid/v1:batchAdd', [
                    'json' => [
                        'to' => '/topics/'.$topicName,
                        'registration_tokens' => $tokenStrings,
                    ],
                ])
                ->then(static fn(ResponseInterface $response): mixed => Json::decode((string) $response->getBody(), true))
            ;
        }

        $responses = Utils::settle($promises)->wait();

        $result = [];

        foreach ($responses as $topicName => $response) {
            $topicName = (string) $topicName;

            switch ($response['state']) {
                case 'fulfilled':
                    $topicResults = [];

                    foreach ($response['value']['results'] as $index => $tokenResult) {
                        $token = $tokenStrings[$index];

                        if ($tokenResult === []) {
                            $topicResults[$token] = 'OK';

                            continue;
                        }

                        if (isset($tokenResult['error'])) {
                            $topicResults[$token] = $tokenResult['error'];

                            continue;
                        }

                        $topicResults[$token] = 'UNKNOWN';
                    }

                    $result[$topicName] = $topicResults;

                    break;

                case 'rejected':
                    $result[$topicName] = $response['reason']->getMessage(); // @phpstan-ignore typePerfect.noMixedMethodCaller

                    break;
            }
        }

        return $result;
    }

    /**
     * @param array<Topic> $topics
     *
     * @return array<string, array<string, string>>
     */
    public function unsubscribeFromTopics(array $topics, RegistrationTokens $tokens): array
    {
        $promises = [];
        $tokenStrings = $tokens->asStrings();

        foreach ($topics as $topic) {
            $topicName = $topic->value();

            $promises[$topicName] = $this->client
                ->requestAsync('POST', '/iid/v1:batchRemove', [
                    'json' => [
                        'to' => '/topics/'.$topicName,
                        'registration_tokens' => $tokenStrings,
                    ],
                ])
                ->then(static fn(ResponseInterface $response): mixed => Json::decode((string) $response->getBody(), true))
            ;
        }

        $responses = Utils::settle($promises)->wait();

        $result = [];

        foreach ($responses as $topicName => $response) {
            $topicName = (string) $topicName;

            switch ($response['state']) {
                case 'fulfilled':
                    $topicResults = [];

                    foreach ($response['value']['results'] as $index => $tokenResult) {
                        $token = $tokenStrings[$index];

                        if ($tokenResult === []) {
                            $topicResults[$token] = 'OK';

                            continue;
                        }

                        if (isset($tokenResult['error'])) {
                            $topicResults[$token] = (string) $tokenResult['error'];

                            continue;
                        }

                        $topicResults[$token] = 'UNKNOWN';
                    }

                    $result[$topicName] = $topicResults;

                    break;

                case 'rejected':
                    $result[$topicName] = $response['reason']->getMessage(); // @phpstan-ignore typePerfect.noMixedMethodCaller

                    break;
            }
        }

        return $result;
    }

    public function getAppInstanceAsync(RegistrationToken $registrationToken): PromiseInterface
    {
        try {
            $this->assertValidRegistrationToken($registrationToken);
        } catch (Throwable $e) {
            return Create::rejectionFor($this->errorHandler->convertException($e));
        }

        return $this->client
            ->requestAsync('GET', '/iid/'.$registrationToken->value().'?details=true')
            ->then(static function (ResponseInterface $response) use ($registrationToken): AppInstance {
                $data = Json::decode((string) $response->getBody(), true);

                return AppInstance::fromRawData($registrationToken, $data);
            })
            ->otherwise(fn(Throwable $e): PromiseInterface => Create::rejectionFor($this->errorHandler->convertException($e)))
        ;
    }

    /**
     * @throws MessagingException
     */
    public function getAppInstance(RegistrationToken $registrationToken): AppInstance
    {
        try {
            $this->assertValidRegistrationToken($registrationToken);
            $response = $this->client->request('GET', '/iid/'.$registrationToken->value().'?details=true');
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        try {
            $data = Json::decode((string) $response->getBody(), true);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        return AppInstance::fromRawData($registrationToken, $data);
    }

    /**
     * @throws InvalidArgumentException
     */
    private function assertValidRegistrationToken(RegistrationToken $registrationToken): void
    {
        $value = $registrationToken->value();

        if (in_array($value, ['.', '..'], true) || preg_match('/^[A-Za-z0-9:._-]+$/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid registration token.');
        }
    }
}

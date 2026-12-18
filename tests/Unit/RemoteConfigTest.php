<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use DateTimeImmutable;
use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\RemoteConfig\PermissionDenied;
use Kreait\Firebase\Exception\RemoteConfig\RemoteConfigError;
use Kreait\Firebase\Exception\RemoteConfig\ValidationFailed;
use Kreait\Firebase\Exception\RemoteConfig\VersionNotFound;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\RemoteConfig;
use Kreait\Firebase\RemoteConfig\ApiClient;
use Kreait\Firebase\RemoteConfig\Condition;
use Kreait\Firebase\RemoteConfig\ConditionalValue;
use Kreait\Firebase\RemoteConfig\Event\TemplatePublished;
use Kreait\Firebase\RemoteConfig\Event\TemplateRolledBack;
use Kreait\Firebase\RemoteConfig\FindVersions;
use Kreait\Firebase\RemoteConfig\Parameter;
use Kreait\Firebase\RemoteConfig\ParameterGroup;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\RemoteConfig\Version;
use Kreait\Firebase\RemoteConfig\VersionNumber;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use stdClass;

use function iterator_to_array;
use function parse_str;

/**
 * @internal
 */
final class RemoteConfigTest extends TestCase
{
    public function testItDispatchesEventsAfterPublishingAndRollingBackTemplates(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $client = new Client(['handler' => new MockHandler([
            new Response(200, ['ETag' => 'published-etag'], $this->templateResponse('2')),
            new Response(200, ['ETag' => 'rollback-etag'], $this->templateResponse('3', '1')),
        ])]);

        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', $client, new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
            $dispatcher,
        );

        $template = Template::new();
        $etag = $remoteConfig->publish($template);
        $versionNumber = VersionNumber::fromValue(1);
        $rolledBackTemplate = $remoteConfig->rollbackToVersion($versionNumber);

        $published = $dispatcher->events[0];
        $this->assertInstanceOf(TemplatePublished::class, $published);
        $this->assertSame('2', (string) $published->publishedTemplate->version()?->versionNumber());
        $this->assertSame($etag, $published->etag);

        $rolledBack = $dispatcher->events[1];
        $this->assertInstanceOf(TemplateRolledBack::class, $rolledBack);
        $this->assertSame($versionNumber, $rolledBack->rollbackTargetVersionNumber);
        $this->assertSame($rolledBackTemplate, $rolledBack->activeTemplate);
        $this->assertSame('3', (string) $rolledBack->activeTemplate->version()?->versionNumber());
    }

    public function testGetByVersionTypesListVersionsPaginationAndNotFound(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['ETag' => 'e1'], $this->templateResponse('5')),
            new Response(200, ['ETag' => 'e2'], $this->templateResponse('5')),
            new Response(200, ['ETag' => 'e3'], $this->templateResponse('5')),
            new Response(200, ['ETag' => 'e4'], $this->templateResponse('5')),
            new Response(200, [], Json::encode([
                'versions' => [Json::decode($this->templateResponse('5'), true)['version']],
                'nextPageToken' => 'page2',
            ])),
            new Response(200, [], Json::encode([
                'versions' => [
                    Json::decode($this->templateResponse('4'), true)['version'],
                    Json::decode($this->templateResponse('3'), true)['version'],
                ],
            ])),
            new Response(200, [], Json::encode([
                'versions' => [Json::decode($this->templateResponse('5'), true)['version']],
            ])),
        ]))]);

        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', $client, new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );

        $template = $remoteConfig->get();
        $version = $template->version();
        $this->assertInstanceOf(Version::class, $version);

        $this->assertSame('5', (string) $remoteConfig->get($version)->version()?->versionNumber());
        $this->assertSame('5', (string) $remoteConfig->get($version->versionNumber())->version()?->versionNumber());
        $this->assertSame('5', (string) $remoteConfig->get('5')->version()?->versionNumber());

        $listed = iterator_to_array($remoteConfig->listVersions(FindVersions::all()->withLimit(2)));
        $this->assertCount(2, $listed);

        $this->expectException(VersionNotFound::class);
        $remoteConfig->getVersion(999);
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function testUnknownGroupConditionFailsBeforeSending(bool $validateOnly, bool $asArray): void
    {
        $mock = new MockHandler();
        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', new Client(['handler' => $mock]), new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );
        $parameter = Parameter::named('flag')->withConditionalValue(ConditionalValue::basedOn('missing'));
        $template = Template::new()->withParameterGroup(ParameterGroup::named('group')->withParameter($parameter));
        $input = $asArray ? $template->jsonSerialize() : $template;

        try {
            if ($validateOnly) {
                $remoteConfig->validate($input);
            } else {
                $remoteConfig->publish($input);
            }
            $this->fail('Expected an unknown condition to be rejected.');
        } catch (ValidationFailed $e) {
            $this->assertStringContainsString('missing', $e->getMessage());
            $this->assertNull($mock->getLastRequest());
        }
    }

    public function testRemovedConditionFailsValidationButInvalidArrayStillFailsOnImport(): void
    {
        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', new Client(['handler' => new MockHandler()]), new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );
        $template = Template::new()
            ->withCondition(Condition::named('enabled'))
            ->withParameter(Parameter::named('flag')->withConditionalValue(ConditionalValue::basedOn('enabled')))
            ->withRemovedCondition('enabled');

        try {
            $remoteConfig->validate($template);
            $this->fail('Expected the removed condition to be rejected.');
        } catch (ValidationFailed $e) {
            $this->assertStringContainsString('enabled', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $remoteConfig->validate($template->jsonSerialize());
    }

    public function testApiRequestsSendExpectedUrlsHeadersAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['ETag' => 'e1'], $this->templateResponse('5')),
            new Response(200, ['ETag' => 'e2'], $this->templateResponse('4')),
            new Response(200, ['ETag' => 'e3'], $this->templateResponse('6')),
            new Response(200, ['ETag' => 'e4'], $this->templateResponse('6')),
            new Response(200, ['ETag' => 'e5'], $this->templateResponse('7')),
            new Response(200, [], Json::encode(['versions' => []])),
            new Response(200, [], Json::encode(['versions' => []])),
            new Response(200, ['ETag' => 'e6'], $this->templateResponse('8', '4')),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', new Client(['handler' => $stack]), new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );

        $current = $remoteConfig->get();
        $remoteConfig->get(4);
        $remoteConfig->publish(Template::fromArray($current->jsonSerialize(), $current->etag()));
        $remoteConfig->publish(Template::fromArray([], ''));
        $remoteConfig->validate(Template::fromArray([], 'etag-2'));
        iterator_to_array($remoteConfig->listVersions(FindVersions::all()));
        iterator_to_array($remoteConfig->listVersions(
            FindVersions::all()
                ->startingAt(new DateTimeImmutable('2026-01-01T00:00:00Z'))
                ->endingAt(new DateTimeImmutable('2026-02-01T00:00:00Z'))
                ->upToVersion(VersionNumber::fromValue(10))
                ->withPageSize(5),
        ));
        $remoteConfig->rollbackToVersion(4);

        // get() without version uses version_number=0; explicit version sends its string value
        parse_str($requests[0]->getUri()->getQuery(), $defaultGetQuery);
        $this->assertSame(['version_number' => '0'], $defaultGetQuery);

        parse_str($requests[1]->getUri()->getQuery(), $versionGetQuery);
        $this->assertSame(['version_number' => '4'], $versionGetQuery);

        // publish() omits validate_only and forwards Content-Type and If-Match (including empty ETag)
        $this->assertSame('', $requests[2]->getUri()->getQuery());
        $this->assertSame('application/json; UTF-8', $requests[2]->getHeaderLine('Content-Type'));
        $this->assertSame('e1', $requests[2]->getHeaderLine('If-Match'));

        $this->assertSame('', $requests[3]->getHeaderLine('If-Match'));

        // validate() sends validate_only=true and If-Match
        parse_str($requests[4]->getUri()->getQuery(), $validateQuery);
        $this->assertSame(['validate_only' => 'true'], $validateQuery);
        $this->assertSame('etag-2', $requests[4]->getHeaderLine('If-Match'));

        // listVersions() omits null parameters and formats provided ones
        $this->assertStringEndsWith('/projects/project-id/remoteConfig:listVersions', $requests[5]->getUri()->getPath());
        $this->assertSame('', $requests[5]->getUri()->getQuery());

        parse_str($requests[6]->getUri()->getQuery(), $filteredListQuery);
        $this->assertSame([
            'startTime' => '2026-01-01T00:00:00.000Z',
            'endTime' => '2026-02-01T00:00:00.000Z',
            'endVersionNumber' => '10',
            'pageSize' => '5',
        ], $filteredListQuery);

        // rollbackToVersion() posts JSON version_number to :rollback
        $this->assertSame('POST', $requests[7]->getMethod());
        $this->assertStringEndsWith('/projects/project-id/remoteConfig:rollback', $requests[7]->getUri()->getPath());
        $this->assertSame(['version_number' => '4'], Json::decode((string) $requests[7]->getBody(), true));
    }

    public function testMalformedResponsesAndInvalidPaginationThrowRemoteConfigError(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], 'null'),
            new Response(200, [], '[]'),
            new Response(200, [], '{"parameters":{"a":false}}'),
            new Response(200, [], '{"parameters":{"a":{"conditionalValues":123}}}'),
            new Response(200, [], '{"parameterGroups":{"g":{"parameters":"bad"}}}'),
            new Response(200, [], '{"parameterGroups":{"g":{"parameters":{"p":{"conditionalValues":123}}}}}'),
            new Response(200, [], '<html>bad</html>'),
            new Response(200, [], '{"versions":null}'),
            new Response(200, [], '{"versions":{}}'),
            new Response(200, [], '{"versions":[null]}'),
            new Response(200, [], '{"versions":[],"nextPageToken":""}'),
            new Response(200, [], '{"versions":[],"nextPageToken":123}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', new Client(['handler' => $stack]), new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );

        foreach ([
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): Template => $remoteConfig->get(),
            static fn(): array => iterator_to_array($remoteConfig->listVersions()),
            static fn(): array => iterator_to_array($remoteConfig->listVersions()),
            static fn(): array => iterator_to_array($remoteConfig->listVersions()),
            static fn(): array => iterator_to_array($remoteConfig->listVersions()),
        ] as $index => $call) {
            try {
                $call();
                $this->fail('Expected RemoteConfigError for case #'.$index);
            } catch (RemoteConfigError) {
                // Expected
            }
        }

        $this->assertSame([], iterator_to_array($remoteConfig->listVersions()));
        $this->assertCount(12, $requests);

        $this->expectException(RemoteConfigError::class);
        iterator_to_array($remoteConfig->listVersions());
    }

    public function testListVersionsPropagatesExceptionsThrownIntoGenerator(): void
    {
        $remoteConfig = new RemoteConfig(
            new ApiClient(
                'project-id',
                new Client([
                    'handler' => new MockHandler([
                        new Response(200, [], Json::encode([
                            'versions' => [Json::decode($this->templateResponse('5'), true)['version']],
                        ])),
                    ]),
                ]),
                new RemoteConfigApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        $versions = $remoteConfig->listVersions();
        $this->assertInstanceOf(Generator::class, $versions);
        $current = $versions->current();
        $this->assertInstanceOf(Version::class, $current);
        $this->assertSame('5', (string) $current->versionNumber());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('cancelled');
        $versions->throw(new LogicException('cancelled'));
    }

    public function testPublishStillFailsWhenClientDisablesHttpErrors(): void
    {
        $remoteConfig = new RemoteConfig(
            new ApiClient(
                'project-id',
                new Client([
                    'handler' => new MockHandler([
                        new Response(400, [], '{"error":{"message":"INVALID_ARGUMENT"}}'),
                        new Response(403, [], '{"error":{"message":"PERMISSION_DENIED"}}'),
                    ]),
                    'http_errors' => false,
                ]),
                new RemoteConfigApiExceptionConverter(new ErrorResponseParser()),
            ),
        );

        try {
            $remoteConfig->publish(Template::new());
            $this->fail('Expected RemoteConfigError on 400 response.');
        } catch (RemoteConfigError) {
            // Expected
        }

        $this->expectException(PermissionDenied::class);
        $remoteConfig->publish(Template::new());
    }

    public function testNumericNamesRoundTripAndEncodeMapsAsJsonObjects(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['ETag' => 'etag-1'], '{"conditions":[{"name":"123","expression":"true"}],"parameters":{"123":{"defaultValue":{"value":"v"},"conditionalValues":{"123":{"value":"cv"}}}},"parameterGroups":{"123":{"parameters":{"456":{"defaultValue":{"value":"gv"}}}}}}'),
            new Response(200, ['ETag' => 'etag-2'], '{}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $remoteConfig = new RemoteConfig(
            new ApiClient('project-id', new Client(['handler' => $stack]), new RemoteConfigApiExceptionConverter(new ErrorResponseParser())),
        );

        $fetched = $remoteConfig->get();
        $this->assertSame('123', $fetched->parameters()['123']->name());
        $this->assertSame('123', $fetched->parameters()['123']->conditionalValues()[0]->conditionName());
        $this->assertSame('123', $fetched->parameterGroups()['123']->name());
        $this->assertSame('456', $fetched->parameterGroups()['123']->parameters()['456']->name());

        $zeroTemplate = Template::new()
            ->withCondition(Condition::named('0'))
            ->withParameter(Parameter::named('0', 'val')->withConditionalValue(ConditionalValue::basedOn('0')->withValue('cval')))
            ->withParameterGroup(
                ParameterGroup::named('0')->withParameter(
                    Parameter::named('0', 'gval')->withConditionalValue(ConditionalValue::basedOn('0')->withValue('gcval')),
                ),
            );

        $remoteConfig->publish($zeroTemplate);

        $body = Json::decode((string) $requests[1]->getBody(), false);
        $this->assertInstanceOf(stdClass::class, $body);

        $parameters = $body->parameters;
        $this->assertInstanceOf(stdClass::class, $parameters);
        $paramZero = $parameters->{'0'};
        $this->assertInstanceOf(stdClass::class, $paramZero);
        $paramConditionals = $paramZero->conditionalValues;
        $this->assertInstanceOf(stdClass::class, $paramConditionals);
        $paramCondZero = $paramConditionals->{'0'};
        $this->assertInstanceOf(stdClass::class, $paramCondZero);
        $this->assertSame('cval', $paramCondZero->value);

        $groups = $body->parameterGroups;
        $this->assertInstanceOf(stdClass::class, $groups);
        $groupZero = $groups->{'0'};
        $this->assertInstanceOf(stdClass::class, $groupZero);
        $groupParams = $groupZero->parameters;
        $this->assertInstanceOf(stdClass::class, $groupParams);
        $groupParamZero = $groupParams->{'0'};
        $this->assertInstanceOf(stdClass::class, $groupParamZero);
        $groupConditionals = $groupParamZero->conditionalValues;
        $this->assertInstanceOf(stdClass::class, $groupConditionals);
        $groupCondZero = $groupConditionals->{'0'};
        $this->assertInstanceOf(stdClass::class, $groupCondZero);
        $this->assertSame('gcval', $groupCondZero->value);
    }

    private function templateResponse(string $versionNumber, ?string $rollbackSource = null): string
    {
        $version = [
            'versionNumber' => $versionNumber,
            'updateTime' => '2026-01-01T00:00:00Z',
            'updateUser' => [],
            'updateOrigin' => 'REST_API',
            'updateType' => $rollbackSource === null ? 'INCREMENTAL_UPDATE' : 'ROLLBACK',
        ];

        if ($rollbackSource !== null) {
            $version['rollbackSource'] = $rollbackSource;
        }

        return Json::encode(['version' => $version]);
    }
}

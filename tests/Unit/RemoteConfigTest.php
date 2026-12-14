<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Exception\RemoteConfig\VersionNotFound;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\RemoteConfig;
use Kreait\Firebase\RemoteConfig\ApiClient;
use Kreait\Firebase\RemoteConfig\Event\TemplatePublished;
use Kreait\Firebase\RemoteConfig\Event\TemplateRolledBack;
use Kreait\Firebase\RemoteConfig\FindVersions;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\RemoteConfig\Version;
use Kreait\Firebase\RemoteConfig\VersionNumber;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;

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

        $this->assertSame('5', (string) $remoteConfig->get($version->versionNumber())->version()?->versionNumber());
        $this->assertSame('5', (string) $remoteConfig->get('5')->version()?->versionNumber());

        $listed = iterator_to_array($remoteConfig->listVersions(FindVersions::all()->withLimit(2)));
        $this->assertCount(2, $listed);

        $this->expectException(VersionNotFound::class);
        $remoteConfig->getVersion(999);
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

        $remoteConfig->get();
        $remoteConfig->get(4);
        $remoteConfig->publish(Template::fromArray([], 'etag-1'));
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
        $this->assertSame('etag-1', $requests[2]->getHeaderLine('If-Match'));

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

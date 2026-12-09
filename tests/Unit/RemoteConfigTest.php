<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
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

use function iterator_to_array;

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

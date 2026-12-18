<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\RemoteConfig;

use DateTimeImmutable;
use Kreait\Firebase\RemoteConfig\FindVersions;
use Kreait\Firebase\RemoteConfig\VersionNumber;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class FindVersionsTest extends TestCase
{
    public function testBuilderAndArrayAliases(): void
    {
        $since = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $until = new DateTimeImmutable('2026-02-01T00:00:00Z');

        $all = FindVersions::all();
        $withSince = $all->startingAt($since);
        $withUntil = $withSince->endingAt($until);
        $withVersion = $withUntil->upToVersion(VersionNumber::fromValue(10));
        $withPageSize = $withVersion->withPageSize(5);
        $built = $withPageSize->withLimit(20);

        $this->assertNotSame($all, $withSince);
        $this->assertNotSame($withSince, $withUntil);
        $this->assertNotSame($withUntil, $withVersion);
        $this->assertNotSame($withVersion, $withPageSize);
        $this->assertNotSame($withPageSize, $built);

        $this->assertEquals($since, $built->since());
        $this->assertEquals($until, $built->until());
        $this->assertSame('10', (string) $built->lastVersionNumber());
        $this->assertSame(5, $built->pageSize());
        $this->assertSame(20, $built->limit());

        $fromArray = FindVersions::fromArray([
            'startingAt' => '2026-01-01T00:00:00Z',
            'endingAt' => '2026-02-01T00:00:00Z',
            'lastVersionBeing' => 10,
            'pageSize' => 5,
            'limit' => 20,
        ]);

        $this->assertEquals($since, $fromArray->since());
        $this->assertEquals($until, $fromArray->until());
        $this->assertSame('10', (string) $fromArray->lastVersionNumber());
        $this->assertSame(5, $fromArray->pageSize());
        $this->assertSame(20, $fromArray->limit());
    }

    public function testArrayBoundariesAndAliasPrecedence(): void
    {
        $empty = FindVersions::fromArray([]);
        $this->assertNull($empty->pageSize());
        $this->assertNull($empty->limit());

        $minimums = FindVersions::fromArray([
            'pageSize' => 1,
            'limit' => 1,
        ]);

        $this->assertSame(1, $minimums->pageSize());
        $this->assertSame(1, $minimums->limit());

        $precedence = FindVersions::fromArray([
            'startingAt' => '2026-01-01T00:00:00Z',
            'startTime' => '2026-01-02T00:00:00Z',
            'since' => '2026-01-03T00:00:00Z',
            'endingAt' => '2026-02-01T00:00:00Z',
            'endTime' => '2026-02-02T00:00:00Z',
            'until' => '2026-02-03T00:00:00Z',
            'lastVersionBeing' => 10,
            'endVersionNumber' => 11,
            'up_to_version' => 12,
            'pageSize' => 5,
            'page_size' => 6,
        ]);

        $this->assertEquals(new DateTimeImmutable('2026-01-01T00:00:00Z'), $precedence->since());
        $this->assertEquals(new DateTimeImmutable('2026-02-01T00:00:00Z'), $precedence->until());
        $this->assertSame('10', (string) $precedence->lastVersionNumber());
        $this->assertSame(5, $precedence->pageSize());

        $secondary = FindVersions::fromArray([
            'startTime' => '2026-01-02T00:00:00Z',
            'since' => '2026-01-03T00:00:00Z',
            'endTime' => '2026-02-02T00:00:00Z',
            'until' => '2026-02-03T00:00:00Z',
            'endVersionNumber' => 11,
            'up_to_version' => 12,
            'page_size' => 6,
        ]);

        $this->assertEquals(new DateTimeImmutable('2026-01-02T00:00:00Z'), $secondary->since());
        $this->assertEquals(new DateTimeImmutable('2026-02-02T00:00:00Z'), $secondary->until());
        $this->assertSame('11', (string) $secondary->lastVersionNumber());
        $this->assertSame(6, $secondary->pageSize());
    }
}

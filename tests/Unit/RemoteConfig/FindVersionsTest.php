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
}

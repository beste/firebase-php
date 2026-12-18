<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Uri;
use Kreait\Firebase\Database\ApiClient;
use Kreait\Firebase\Database\Reference;
use Kreait\Firebase\Database\Snapshot;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class SnapshotTest extends TestCase
{
    private Reference $ref;

    protected function setUp(): void
    {
        $apiClient = new ApiClient(
            new Client(['handler' => new MockHandler()]),
            UrlBuilder::create('https://project.firebaseio.com'),
            new DatabaseApiExceptionConverter(new ErrorResponseParser()),
        );
        $this->ref = new Reference(new Uri('https://project.firebaseio.com/parent'), $apiClient);
    }

    public function testMetadataAndExistence(): void
    {
        $present = new Snapshot($this->ref, 'value');
        $absent = new Snapshot($this->ref, null);

        $this->assertSame($this->ref, $present->getReference());
        $this->assertSame('parent', $present->getKey());
        $this->assertTrue($present->exists());
        $this->assertFalse($present->hasChildren());
        $this->assertSame(0, $present->numChildren());
        $this->assertSame('value', $present->getValue());

        $this->assertFalse($absent->exists());
        $this->assertNull($absent->getValue());
    }

    public function testChildrenAndNonAlphabeticalKeys(): void
    {
        // Regression for https://github.com/beste/firebase-php/issues/212
        $snapshot = new Snapshot($this->ref, [
            'childKey' => 'value',
            'nested' => ['deep' => 42],
            '123' => 'numeric',
            '-abc' => 'dash',
        ]);

        $this->assertTrue($snapshot->hasChildren());
        $this->assertSame(4, $snapshot->numChildren());

        $child = $snapshot->getChild('childKey');
        $this->assertSame('childKey', $child->getKey());
        $this->assertSame('value', $child->getValue());
        $this->assertSame(42, $snapshot->getChild('nested/deep')->getValue());
        $this->assertSame(42, $snapshot->getChild('/nested/deep/')->getValue());
        $this->assertNull($snapshot->getChild('absent')->getValue());

        $this->assertTrue($snapshot->hasChild('123'));
        $this->assertTrue($snapshot->hasChild('/nested/deep/'));
        $this->assertTrue($snapshot->hasChild('-abc'));
        $this->assertFalse($snapshot->hasChild('absent'));
    }
}

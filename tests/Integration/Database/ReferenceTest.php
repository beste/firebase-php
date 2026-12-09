<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Database;

use Kreait\Firebase\Contract\Database;
use Kreait\Firebase\Exception\OutOfRangeException;
use Kreait\Firebase\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 */
#[Group('database-emulator')]
#[Group('emulator')]
final class ReferenceTest extends DatabaseTestCase
{
    public function testCrudLifecycle(): void
    {
        $root = self::$db->getReference(self::$refPrefix);

        // Set & get scalars, arrays, and non-latin UTF-8 (issue #1031)
        $payload = [
            'string' => 'value',
            'int' => 1,
            'true' => true,
            'false' => false,
            'nested' => [['content' => 'لقد تعطل']],
            'first' => 'value',
            'second' => ['a' => 'keep', 'b' => 'drop'],
        ];
        $root->set($payload);
        $this->assertEqualsCanonicalizing($payload, $root->getValue());

        // Child keys on object vs scalar
        $this->assertEqualsCanonicalizing(array_keys($payload), $root->getChildKeys());

        try {
            $root->getChild('string')->getChildKeys();
            $this->fail('Expected OutOfRangeException when fetching child keys of a scalar.');
        } catch (OutOfRangeException) {
            // Expected
        }

        // Update & removeChildren
        $root->update(['first' => 'updated', 'third' => 'new']);
        $root->removeChildren(['second/b', 'string']);

        $snapshot = $root->getSnapshot();
        $this->assertSame('updated', $snapshot->getChild('first')->getValue());
        $this->assertSame('new', $snapshot->getChild('third')->getValue());
        $this->assertSame(['a' => 'keep'], $snapshot->getChild('second')->getValue());
        $this->assertFalse($snapshot->hasChild('string'));

        // Remove single child & set(null) as remove
        $root->getChild('third')->remove();
        $root->getChild('int')->set(null);
        $afterRemove = $root->getSnapshot();
        $this->assertFalse($afterRemove->hasChild('third'));
        $this->assertFalse($afterRemove->hasChild('int'));

        // Push with value, empty push (key generation only), and server timestamp
        $listRef = $root->getChild('pushed');
        $emptyKey = $listRef->push()->getKey();
        $this->assertIsString($emptyKey);
        $this->assertSame(0, $listRef->getSnapshot()->numChildren());

        $pushedRef = $listRef->push(['updatedAt' => Database::SERVER_TIMESTAMP]);
        $pushedValue = $pushedRef->getValue();
        $this->assertIsArray($pushedValue);
        $this->assertIsInt($pushedValue['updatedAt']);
    }
}

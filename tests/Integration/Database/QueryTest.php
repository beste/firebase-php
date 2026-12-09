<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Database;

use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Exception\Database\UnsupportedQuery;
use Kreait\Firebase\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_keys;
use function array_values;
use function current;

/**
 * @internal
 */
#[Group('database-emulator')]
#[Group('emulator')]
final class QueryTest extends DatabaseTestCase
{
    public function testOrderingAndFiltering(): void
    {
        $ref = self::$db->getReference(self::$refPrefix);

        $rules = RuleSet::private()->getRules();
        $rules['rules'][self::$refPrefix] = [
            'byValue' => ['.indexOn' => '.value'],
            'byChild' => ['.indexOn' => ['child/grandchild']],
            'limitToLast' => ['.indexOn' => ['key']],
        ];
        self::$db->updateRules(RuleSet::fromArray($rules));

        try {
            $ref->set([
                'byKey' => ['b' => 1, 'a' => 2],
                'byValue' => ['k1' => 2, 'k2' => 1],
                'byChild' => [
                    'first' => ['child' => ['grandchild' => 3]],
                    'second' => ['child' => ['grandchild' => 4]],
                    'third' => ['child' => ['grandchild' => 1]],
                    'fourth' => ['child' => ['grandchild' => 2]],
                ],
                'limitToLast' => [
                    'a' => ['key' => 1],
                    'b' => ['key' => 3],
                    'c' => ['key' => 2],
                ],
            ]);

            $this->assertSame(['a' => 2, 'b' => 1], $ref->getChild('byKey')->orderByKey()->getValue());
            $this->assertSame([1, 2], array_values($ref->getChild('byValue')->orderByValue()->getValue()));
            $this->assertSame(
                ['third', 'fourth', 'first', 'second'],
                array_keys($ref->getChild('byChild')->orderByChild('child/grandchild')->getValue()),
            );
            $this->assertSame(
                ['key' => 3],
                current($ref->getChild('limitToLast')->orderByChild('key')->limitToLast(1)->getValue()),
            );

            $this->expectException(UnsupportedQuery::class);
            $this->expectExceptionMessage('Index not defined');
            $ref->getChild('unindexed')->orderByValue()->getSnapshot();
        } finally {
            self::$db->updateRules(RuleSet::private());
        }
    }
}

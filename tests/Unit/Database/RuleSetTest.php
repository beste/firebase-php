<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Database;

use Kreait\Firebase\Database\RuleSet;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RuleSetTest extends TestCase
{
    public function testPresetsAndWrapping(): void
    {
        $this->assertSame(['rules' => ['.read' => 'auth != null', '.write' => 'auth != null']], RuleSet::default()->getRules());
        $this->assertSame(['rules' => ['.read' => true, '.write' => true]], RuleSet::public()->getRules());
        $this->assertSame(['rules' => ['.read' => false, '.write' => false]], RuleSet::private()->getRules());

        $wrapped = RuleSet::fromArray(['.read' => true]);
        $this->assertSame(['rules' => ['.read' => true]], $wrapped->getRules());
        $this->assertSame($wrapped->getRules(), $wrapped->jsonSerialize());
    }
}

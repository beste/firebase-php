<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Database;

use Kreait\Firebase\Contract\Database;
use Kreait\Firebase\Database\Reference;
use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Exception\Database\PermissionDenied;
use Kreait\Firebase\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 */
#[Group('emulator')]
final class AuthVariableOverrideTest extends DatabaseTestCase
{
    public function testAuthVariableOverrideEnforcesSecurityRules(): void
    {
        $uid = self::randomString('uid');

        $rules = RuleSet::private()->getRules();
        $rules['rules'][self::$refPrefix] = [
            'ownerReadOnly' => ['.read' => 'auth.uid === "'.$uid.'"'],
            'otherUserOnly' => ['.read' => 'auth.uid === "someone-else"'],
            'publicRead' => ['.read' => true],
            'authRequired' => ['.read' => 'auth != null'],
        ];
        self::$db->updateRules(RuleSet::fromArray($rules));

        self::$db->getReference(self::$refPrefix)->set([
            'ownerReadOnly' => 'secret',
            'publicRead' => 'public',
        ]);

        try {
            $userDb = $this->databaseWithAuthOverride(['uid' => $uid]);
            $unauthDb = $this->databaseWithAuthOverride(null);

            $this->assertSame('secret', $userDb->getReference(self::$refPrefix.'/ownerReadOnly')->getValue());
            $this->assertSame('public', $unauthDb->getReference(self::$refPrefix.'/publicRead')->getValue());

            foreach ([
                fn(): Reference => $userDb->getReference(self::$refPrefix.'/ownerReadOnly')->set('not allowed'),
                fn(): mixed => $userDb->getReference(self::$refPrefix.'/otherUserOnly')->getValue(),
                fn(): mixed => $unauthDb->getReference(self::$refPrefix.'/authRequired')->getValue(),
            ] as $deniedOperation) {
                try {
                    $deniedOperation();
                    $this->fail('Expected PermissionDenied.');
                } catch (PermissionDenied) {
                    // Expected
                }
            }
        } finally {
            self::$db->updateRules(RuleSet::private());
        }
    }

    /**
     * @param array<non-empty-string, mixed>|null $override
     */
    private function databaseWithAuthOverride(?array $override): Database
    {
        $this->assertNotNull(self::$rtdbUrl);

        return self::$factory
            ->withDatabaseUri(self::$rtdbUrl)
            ->withDatabaseAuthVariableOverride($override)
            ->createDatabase();
    }
}

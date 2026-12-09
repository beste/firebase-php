<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Database;

use Kreait\Firebase\Database\Transaction;
use Kreait\Firebase\Exception\Database\TransactionFailed;
use Kreait\Firebase\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 */
#[Group('database-emulator')]
#[Group('emulator')]
final class TransactionTest extends DatabaseTestCase
{
    public function testTransactionSetRemoveAndConflictDetection(): void
    {
        $ref = self::$db->getReference(self::$refPrefix);

        // Set in transaction
        self::$db->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->set($ref, 'initial');
        });
        $this->assertSame('initial', $ref->getValue());

        // Set conflict when remote changes after snapshot
        try {
            self::$db->runTransaction(static function (Transaction $transaction) use ($ref): void {
                $transaction->snapshot($ref);
                $ref->set('external-1');
                $transaction->set($ref, 'conflicting');
            });
            $this->fail('Expected TransactionFailed on conflicting set.');
        } catch (TransactionFailed) {
            // Expected
        }

        // Remove conflict when remote changes after snapshot
        try {
            self::$db->runTransaction(static function (Transaction $transaction) use ($ref): void {
                $transaction->snapshot($ref);
                $ref->set('external-2');
                $transaction->remove($ref);
            });
            $this->fail('Expected TransactionFailed on conflicting remove.');
        } catch (TransactionFailed) {
            // Expected
        }

        // Remove in transaction
        self::$db->runTransaction(static function (Transaction $transaction) use ($ref): void {
            $transaction->snapshot($ref);
            $transaction->remove($ref);
        });
        $this->assertNull($ref->getValue());
    }
}

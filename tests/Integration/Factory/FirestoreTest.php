<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Factory;

use Exception;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Kreait\Firebase\Util;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * @internal
 */
#[Group('grpc')]
#[RequiresPhpExtension('grpc')]
final class FirestoreTest extends IntegrationTestCase
{
    public function testDefaultAndUnknownDatabase(): void
    {
        $documentName = __FUNCTION__.self::randomString();

        $default = self::$factory->createFirestore()->database()->collection(__FUNCTION__);
        $explicit = self::$factory->createFirestore('(default)')->database()->collection(__FUNCTION__);

        try {
            $default->document($documentName)->create(['field' => 'value']);

            $snapshot = $explicit->document($documentName)->snapshot();
            $this->assertTrue($snapshot->exists());
            $this->assertSame(['field' => 'value'], $snapshot->data());
        } finally {
            $default->document($documentName)->delete();
        }

        $unknownName = self::randomString();
        $this->expectException(Exception::class);
        $this->expectExceptionMessageMatches("/{$unknownName}/");

        self::$factory->createFirestore($unknownName)->database()->collection('foo')->document($documentName)->create();
    }

    public function testCustomDatabaseAndAdditionalConfig(): void
    {
        $customDbName = Util::getenv('TEST_FIRESTORE_CUSTOM_DB_NAME');
        if ($customDbName === null) {
            $this->markTestSkipped('No custom Firestore DB name set via `TEST_FIRESTORE_CUSTOM_DB_NAME`');
        }

        $documentName = __FUNCTION__.self::randomString();
        $byArg = self::$factory->createFirestore($customDbName)->database()->collection(__FUNCTION__);
        $byConfig = self::$factory
            ->withFirestoreClientConfig(['database' => $customDbName])
            ->createFirestore()
            ->database()
            ->collection(__FUNCTION__);

        try {
            $byArg->document($documentName)->create(['ok' => true]);
            $this->assertTrue($byConfig->document($documentName)->snapshot()->exists());
        } finally {
            $byArg->document($documentName)->delete();
        }
    }
}

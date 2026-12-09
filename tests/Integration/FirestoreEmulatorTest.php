<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Kreait\Firebase\Factory;
use Kreait\Firebase\Util;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Group('emulator')]
#[RequiresPhpExtension('grpc')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FirestoreEmulatorTest extends TestCase
{
    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (Util::firestoreEmulatorHost() === null) {
            self::markTestSkipped('The Firestore emulator must be running');
        }
    }

    public function testItWorksWithoutUsableCredentials(): void
    {
        Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', 'credentials-must-not-be-used');

        $document = (new Factory())
            ->withProjectId('demo-firebase-php')
            ->createFirestore()
            ->database()
            ->collection('tests')
            ->newDocument();

        try {
            $document->set(['field' => 'value']);

            $snapshot = $document->snapshot();
            $this->assertTrue($snapshot->exists());
            $this->assertSame(['field' => 'value'], $snapshot->data());
        } finally {
            $document->delete();
        }

        $this->assertFalse($document->snapshot()->exists());
    }
}

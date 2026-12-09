<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Iterator;
use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Util;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function in_array;
use function random_bytes;

/**
 * @internal
 */
#[Group('database-emulator')]
#[Group('emulator')]
final class DatabaseEmulatorTest extends TestCase
{
    private Factory $factory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (in_array(Util::rtdbEmulatorHost(), ['0', null], true)) {
            self::markTestSkipped('The Database emulator must be running');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->factory = (new Factory())
            ->withProjectId('demo-firebase-php')
            ->withDatabaseUri('https://demo-firebase-php-default-rtdb.firebaseio.com');
    }

    #[Test]
    #[DataProvider('googleCredentials')]
    #[RunInSeparateProcess]
    public function itWorksWithoutUsableCredentials(?string $credentials): void
    {
        if ($credentials === null) {
            Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
        } else {
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $credentials);
        }
        $database = $this->factory->createDatabase();
        $originalRules = $database->getRuleSet();
        $reference = $database->getReference('tests'.bin2hex(random_bytes(5)));

        try {
            $database->updateRules(RuleSet::private());
            $this->assertSame(RuleSet::private()->getRules(), $database->getRuleSet()->getRules());

            $reference->set('credentialless');
            $this->assertSame('credentialless', $reference->getValue());

            $reference->remove();
            $this->assertNull($reference->getValue());
        } finally {
            $reference->remove();
            $database->updateRules($originalRules);
        }
    }

    /**
     * @return Iterator<string, array{non-empty-string|null}>
     */
    public static function googleCredentials(): Iterator
    {
        yield 'no credentials' => [null];
        yield 'invalid credentials must not be read' => ['credentials-must-not-be-used'];
    }
}

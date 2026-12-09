<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use GuzzleHttp\Client;
use Kreait\Firebase\Contract\Database;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Kreait\Firebase\Util;
use Override;

use function bin2hex;
use function in_array;
use function random_bytes;

/**
 * @internal
 */
abstract class DatabaseTestCase extends IntegrationTestCase
{
    protected static string $refPrefix;

    protected static Database $db;

    protected static Client $apiClient;

    private static bool $databaseInitialized = false;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$rtdbUrl === null) {
            self::markTestSkipped('Database tests require a database URL');
        }

        if (!self::$databaseInitialized) {
            self::$db = self::$factory
                ->withDatabaseUri(self::$rtdbUrl)
                ->createDatabase();

            self::$apiClient = !in_array(Util::rtdbEmulatorHost(), ['0', null], true)
                ? new Client(['http_errors' => false, 'headers' => ['Authorization' => 'Bearer owner']])
                : self::$factory->createApiClient(['http_errors' => false]);

            self::$databaseInitialized = true;
        }

        self::$refPrefix = 'tests'.bin2hex(random_bytes(5));
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        if (self::$databaseInitialized) {
            self::$db->getReference(self::$refPrefix)->remove();
        }

        parent::tearDownAfterClass();
    }
}

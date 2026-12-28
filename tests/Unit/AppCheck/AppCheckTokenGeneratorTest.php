<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Beste\Clock\FrozenClock;
use DateTimeImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Kreait\Firebase\AppCheck\AppCheckTokenGenerator;
use Kreait\Firebase\AppCheck\AppCheckTokenOptions;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

use function ini_get;
use function ini_set;
use function openssl_pkey_export;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function time;

use const OPENSSL_KEYTYPE_RSA;

/**
 * @internal
 */
final class AppCheckTokenGeneratorTest extends TestCase
{
    use AssertsRedactedTraces;

    private static string $privateKey;

    private static string $publicKey;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key);

        $privateKey = '';
        self::assertTrue(openssl_pkey_export($key, $privateKey));
        self::assertIsString($privateKey);

        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);

        self::$privateKey = $privateKey;
        self::$publicKey = $details['key'];
    }

    public function testCreatesSignedCustomTokenWithoutOptions(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $generator = new AppCheckTokenGenerator(
            'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            self::$privateKey,
            FrozenClock::at($now),
        );

        $jwt = $generator->createCustomToken('1:123456789:ios:abcdef');

        JWT::$timestamp = $now->getTimestamp();
        try {
            $headers = new stdClass();
            $payload = (array) JWT::decode($jwt, new Key(self::$publicKey, 'RS256'), $headers);
        } finally {
            JWT::$timestamp = null;
        }

        $this->assertInstanceOf(stdClass::class, $headers);
        $this->assertSame('RS256', $headers->alg);
        $this->assertSame('JWT', $headers->typ);
        $this->assertSame([
            'iss' => 'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            'sub' => 'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            'app_id' => '1:123456789:ios:abcdef',
            'aud' => 'https://firebaseappcheck.googleapis.com/google.firebase.appcheck.v1.TokenExchangeService',
            'iat' => $now->getTimestamp(),
            'exp' => $now->getTimestamp() + 300,
        ], $payload);
    }

    public function testCreatesSignedCustomTokenWithTtlOption(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $generator = new AppCheckTokenGenerator(
            'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            self::$privateKey,
            FrozenClock::at($now),
        );

        $jwt = $generator->createCustomToken('1:123456789:ios:abcdef', AppCheckTokenOptions::fromArray(['ttl' => 1800]));

        JWT::$timestamp = $now->getTimestamp();
        try {
            $payload = (array) JWT::decode($jwt, new Key(self::$publicKey, 'RS256'));
        } finally {
            JWT::$timestamp = null;
        }

        $this->assertSame('1800s', $payload['ttl']);
    }

    public function testOmitsTtlWhenOptionsHaveNullTtl(): void
    {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $generator = new AppCheckTokenGenerator(
            'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            self::$privateKey,
            FrozenClock::at($now),
        );

        $jwt = $generator->createCustomToken('1:123456789:ios:abcdef', AppCheckTokenOptions::fromArray([]));

        JWT::$timestamp = $now->getTimestamp();
        try {
            $payload = (array) JWT::decode($jwt, new Key(self::$publicKey, 'RS256'));
        } finally {
            JWT::$timestamp = null;
        }

        $this->assertArrayNotHasKey('ttl', $payload);
    }

    public function testUsesSystemClockByDefault(): void
    {
        $before = time();
        $generator = new AppCheckTokenGenerator(
            'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            self::$privateKey,
        );

        $jwt = $generator->createCustomToken('1:123456789:ios:abcdef');
        $after = time();

        $payload = (array) JWT::decode($jwt, new Key(self::$publicKey, 'RS256'));

        $this->assertIsInt($payload['iat']);
        $this->assertIsInt($payload['exp']);
        $this->assertGreaterThanOrEqual($before, $payload['iat']);
        $this->assertLessThanOrEqual($after, $payload['iat']);
        $this->assertSame($payload['iat'] + 300, $payload['exp']);
    }

    public function testRedactsPrivateKeyInExceptionTrace(): void
    {
        $keySentinel = 'secret-invalid-private-key-sentinel';
        $generator = new AppCheckTokenGenerator(
            'firebase-adminsdk@project-id.iam.gserviceaccount.com',
            $keySentinel,
        );

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $generator->createCustomToken('1:123456789:ios:abcdef');
            $this->fail('Expected exception for invalid private key.');
        } catch (Throwable $e) {
            $sawRedactedArg = false;

            for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
                $this->assertStringNotContainsString($keySentinel, $current->getMessage());
                $this->assertTraceDoesNotContainSecret($current->getTrace(), $keySentinel, $sawRedactedArg);
            }

            $this->assertTrue($sawRedactedArg);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }
}

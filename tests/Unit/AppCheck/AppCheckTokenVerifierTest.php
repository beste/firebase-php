<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Beste\Cache\InMemoryCache;
use Beste\Json;
use Firebase\JWT\CachedKeySet;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\AppCheck\ApiClient;
use Kreait\Firebase\AppCheck\AppCheckTokenVerifier;
use Kreait\Firebase\Exception\AppCheck\ApiConnectionFailed;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckReplayProtection;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckToken;
use Kreait\Firebase\Exception\AppCheck\InvalidAppCheckToken;
use Kreait\Firebase\Exception\AppCheck\PermissionDenied;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
final class AppCheckTokenVerifierTest extends TestCase
{
    use AssertsRedactedTraces;

    private const string PROJECT_ID = 'project-id';

    private const string APP_ID = '1:123456789:ios:abcdef';

    private const string ISSUER = 'https://firebaseappcheck.googleapis.com/123456789';

    private const string JWKS_URI = 'https://firebaseappcheck.googleapis.com/v1/jwks';

    private static string $primaryPrivateKey;

    /** @var array{kty: string, alg: string, use: string, kid: string, n: string, e: string} */
    private static array $primaryJwk;

    private static string $rotatedPrivateKey;

    /** @var array{kty: string, alg: string, use: string, kid: string, n: string, e: string} */
    private static array $rotatedJwk;

    public static function setUpBeforeClass(): void
    {
        [self::$primaryPrivateKey, self::$primaryJwk] = self::generateKeyPair('kid-1');
        [self::$rotatedPrivateKey, self::$rotatedJwk] = self::generateKeyPair('kid-2');
    }

    public function testVerifiesValidToken(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $claims = $this->validClaims();
        $token = $this->signClaims($claims);

        $response = $verifier->verifyToken($token);

        $this->assertSame(self::APP_ID, $response->appId);
        $this->assertSame(self::APP_ID, $response->token->app_id);
        $this->assertSame(self::APP_ID, $response->token->sub);
        $this->assertSame($claims['aud'], $response->token->aud);
        $this->assertSame($claims['exp'], $response->token->exp);
        $this->assertSame($claims['iat'], $response->token->iat);
        $this->assertSame($claims['iss'], $response->token->iss);
        $this->assertNull($response->alreadyConsumed);
    }

    public function testVerifiesValidTokenWithExplicitAppIdClaim(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $claims = $this->validClaims(['app_id' => '1:123456789:web:custom']);
        $token = $this->signClaims($claims);

        $response = $verifier->verifyToken($token);

        $this->assertSame('1:123456789:web:custom', $response->appId);
        $this->assertSame('1:123456789:web:custom', $response->token->app_id);
        $this->assertSame(self::APP_ID, $response->token->sub);
    }

    public function testVerifiesReplayProtectionWhenConsumeIsTrue(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $apiMock = new MockHandler([
            new Response(200, [], '{}'),
            new Response(200, [], '{"alreadyConsumed":true}'),
        ]);
        $verifier = $this->createVerifier($jwksMock, $apiMock);

        $token = $this->signClaims($this->validClaims());

        $first = $verifier->verifyToken($token, true);
        $second = $verifier->verifyToken($token, true);

        $this->assertFalse($first->alreadyConsumed);
        $this->assertTrue($second->alreadyConsumed);
        $this->assertCount(0, $apiMock);
    }

    public function testWrapsReplayProtectionFailureWithoutExposingToken(): void
    {
        $token = $this->signClaims($this->validClaims());
        $cases = [
            [
                new Response(403, [], '{"error":{"message":"Denied"}}'),
                PermissionDenied::class,
            ],
            [
                new ConnectException(
                    'Connection timed out',
                    new Request('POST', 'https://firebaseappcheck.googleapis.com/v1beta/projects/'.self::PROJECT_ID.':verifyAppCheckToken', [], Json::encode(['app_check_token' => $token])),
                ),
                ApiConnectionFailed::class,
            ],
        ];

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ($cases as [$responseOrException, $expectedPreviousClass]) {
                $jwksMock = new MockHandler([
                    new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
                ]);
                $apiMock = new MockHandler([$responseOrException]);
                $verifier = $this->createVerifier($jwksMock, $apiMock);

                try {
                    $verifier->verifyToken($token, true);
                    $this->fail('Expected FailedToVerifyAppCheckReplayProtection.');
                } catch (FailedToVerifyAppCheckReplayProtection $e) {
                    $previousException = $e->getPrevious();
                    $this->assertInstanceOf($expectedPreviousClass, $previousException);
                    $this->assertNull($previousException->getPrevious());

                    $sawRedactedArg = false;

                    for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
                        $this->assertStringNotContainsString($token, $current->getMessage());
                        $this->assertTraceDoesNotContainSecret($current->getTrace(), $token, $sawRedactedArg);
                    }

                    $this->assertTrue($sawRedactedArg);
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testRejectsExpiredToken(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $now = time();
        $token = $this->signClaims($this->validClaims([
            'iat' => $now - 3600,
            'exp' => $now - 60,
        ]));

        $this->expectException(FailedToVerifyAppCheckToken::class);
        $this->expectExceptionMessage('Expired token');

        $verifier->verifyToken($token);
    }

    public function testRejectsFutureIssuedAtToken(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $now = time();
        $token = $this->signClaims($this->validClaims([
            'iat' => $now + 3600,
            'exp' => $now + 7200,
        ]));

        $this->expectException(FailedToVerifyAppCheckToken::class);

        $verifier->verifyToken($token);
    }

    /**
     * @param array<string, mixed> $overrides
     * @param list<string> $removals
     */
    #[DataProvider('invalidClaimPayloads')]
    public function testRejectsInvalidOrMissingClaims(array $overrides, array $removals): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $claims = $this->validClaims($overrides);
        foreach ($removals as $key) {
            unset($claims[$key]);
        }

        $token = $this->signClaims($claims);

        $this->expectException(FailedToVerifyAppCheckToken::class);

        $verifier->verifyToken($token);
    }

    /**
     * @return Iterator<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    public static function invalidClaimPayloads(): Iterator
    {
        $future = time() + 3600;
        $past = time() - 60;

        yield 'missing exp' => [[], ['exp']];
        yield 'float exp' => [['exp' => $future + 0.5], []];
        yield 'numeric string exp' => [['exp' => (string) $future], []];
        yield 'missing iat' => [[], ['iat']];
        yield 'float iat' => [['iat' => $past + 0.5], []];
        yield 'numeric string iat' => [['iat' => (string) $past], []];
        yield 'missing sub' => [[], ['sub']];
        yield 'empty sub' => [['sub' => ''], []];
        yield 'non-string sub' => [['sub' => 12345], []];
        yield 'missing iss' => [[], ['iss']];
        yield 'empty iss' => [['iss' => ''], []];
        yield 'non-string iss' => [['iss' => 12345], []];
        yield 'wrong issuer' => [['iss' => 'https://example.com/123456789'], []];
        yield 'missing aud' => [[], ['aud']];
        yield 'string aud' => [['aud' => 'projects/'.self::PROJECT_ID], []];
        yield 'non-string aud entry' => [['aud' => ['projects/'.self::PROJECT_ID, 123]], []];
        yield 'wrong audience' => [['aud' => ['projects/123456789', 'projects/other-project']], []];
        yield 'empty app_id' => [['app_id' => ''], []];
        yield 'null app_id' => [['app_id' => null], []];
        yield 'non-string app_id' => [['app_id' => 12345], []];
    }

    public function testRejectsTokenSignedWithWrongKey(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        // Signed with rotated private key, but claiming kid-1
        $token = JWT::encode($this->validClaims(), self::$rotatedPrivateKey, 'RS256', 'kid-1');

        $this->expectException(FailedToVerifyAppCheckToken::class);
        $this->expectExceptionMessage('Signature verification failed');

        $verifier->verifyToken($token);
    }

    public function testCachesJwksAndRefreshesOnKeyRotation(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
            new Response(200, [], Json::encode(['keys' => [self::$primaryJwk, self::$rotatedJwk]])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $token1 = $this->signClaims($this->validClaims(), self::$primaryPrivateKey, 'kid-1');
        $token2 = $this->signClaims($this->validClaims(['sub' => '1:123456789:android:111111']), self::$primaryPrivateKey, 'kid-1');
        $token3 = $this->signClaims($this->validClaims(['sub' => '1:123456789:web:222222']), self::$rotatedPrivateKey, 'kid-2');

        // First call populates the cache (1 JWKS fetch)
        $this->assertSame(self::APP_ID, $verifier->verifyToken($token1)->appId);
        $this->assertCount(1, $jwksMock);

        // Second call uses the cached keyset (no extra JWKS fetch)
        $this->assertSame('1:123456789:android:111111', $verifier->verifyToken($token2)->appId);
        $this->assertCount(1, $jwksMock);

        // Unknown kid triggers a JWKS refresh (2nd JWKS fetch)
        $this->assertSame('1:123456789:web:222222', $verifier->verifyToken($token3)->appId);
        $this->assertCount(0, $jwksMock);
    }

    public function testThrowsInvalidAppCheckTokenOnDecoderLogicExceptionWithoutChainingOrLeakingToken(): void
    {
        $jwksMock = new MockHandler([
            new Response(200, [], Json::encode(['keys' => []])),
        ]);
        $verifier = $this->createVerifier($jwksMock);

        $token = $this->signClaims($this->validClaims());

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $verifier->verifyToken($token);
            $this->fail('Expected InvalidAppCheckToken.');
        } catch (InvalidAppCheckToken $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($token, $e->getMessage());

            $sawRedactedArg = false;
            $this->assertTraceDoesNotContainSecret($e->getTrace(), $token, $sawRedactedArg);
            $this->assertTrue($sawRedactedArg);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testRedactsTokenInFailedVerificationTracesWhenExceptionArgsEnabled(): void
    {
        $now = time();
        $expiredToken = $this->signClaims($this->validClaims([
            'iat' => $now - 3600,
            'exp' => $now - 60,
        ]));
        $missingExpClaims = $this->validClaims();
        unset($missingExpClaims['exp']);
        $missingExpToken = $this->signClaims($missingExpClaims);
        $wrongAudToken = $this->signClaims($this->validClaims(['aud' => ['projects/other']]));
        $malformedToken = 'not-a-valid-jwt-token-sentinel';

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([$expiredToken, $missingExpToken, $wrongAudToken, $malformedToken] as $token) {
                $jwksMock = new MockHandler([
                    new Response(200, [], Json::encode(['keys' => [self::$primaryJwk]])),
                ]);
                $verifier = $this->createVerifier($jwksMock);

                try {
                    $verifier->verifyToken($token);
                    $this->fail('Expected FailedToVerifyAppCheckToken.');
                } catch (FailedToVerifyAppCheckToken $e) {
                    $this->assertNull($e->getPrevious());
                    $this->assertStringNotContainsString($token, $e->getMessage());

                    $sawRedactedArg = false;
                    $this->assertTraceDoesNotContainSecret($e->getTrace(), $token, $sawRedactedArg);
                    $this->assertTrue($sawRedactedArg);
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    private function createVerifier(MockHandler $jwksMock, ?MockHandler $apiMock = null): AppCheckTokenVerifier
    {
        $jwksClient = new Client(['handler' => $jwksMock]);
        $keySet = new CachedKeySet(
            self::JWKS_URI,
            $jwksClient,
            new HttpFactory(),
            new InMemoryCache(),
            21600,
            true,
        );

        $apiClient = new ApiClient(
            new Client([
                'handler' => $apiMock ?? new MockHandler(),
                'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/'.self::PROJECT_ID.'/',
            ]),
            new AppCheckApiExceptionConverter(),
        );

        return new AppCheckTokenVerifier(self::PROJECT_ID, $keySet, $apiClient);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function validClaims(array $overrides = []): array
    {
        $now = time();

        return [
            'aud' => ['projects/123456789', 'projects/'.self::PROJECT_ID],
            'exp' => $now + 3600,
            'iat' => $now - 60,
            'iss' => self::ISSUER,
            'sub' => self::APP_ID,
            ...$overrides,
        ];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function signClaims(array $claims, ?string $privateKey = null, string $kid = 'kid-1'): string
    {
        return JWT::encode($claims, $privateKey ?? self::$primaryPrivateKey, 'RS256', $kid);
    }

    /**
     * @return array{0: string, 1: array{kty: string, alg: string, use: string, kid: string, n: string, e: string}}
     */
    private static function generateKeyPair(string $kid): array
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
        self::assertIsArray($details['rsa']);
        self::assertIsString($details['rsa']['n']);
        self::assertIsString($details['rsa']['e']);

        return [
            $privateKey,
            [
                'kty' => 'RSA',
                'alg' => 'RS256',
                'use' => 'sig',
                'kid' => $kid,
                'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            ],
        ];
    }
}

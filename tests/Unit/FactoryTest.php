<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Cache\InMemoryCache;
use Beste\Clock\FrozenClock;
use Beste\Json;
use Closure;
use CuyZ\Valinor\Cache\FileSystemCache;
use DateTimeImmutable;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use JsonException;
use JsonSerializable;
use Kreait\Firebase\Exception\Database\ApiConnectionFailed as DatabaseApiConnectionFailed;
use Kreait\Firebase\Exception\Database\DatabaseError;
use Kreait\Firebase\Exception\Database\PermissionDenied as DatabasePermissionDenied;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded as MessagingQuotaExceeded;
use Kreait\Firebase\Exception\RemoteConfig\PermissionDenied as RemoteConfigPermissionDenied;
use Kreait\Firebase\Exception\RuntimeException as FirebaseRuntimeException;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Http\HttpClientOptions;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Event\MessagesSent;
use Kreait\Firebase\RemoteConfig\Event\TemplatePublished;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\Util;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

use function count;
use function file_exists;
use function file_put_contents;
use function glob;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function print_r;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

use const OPENSSL_KEYTYPE_RSA;

/**
 * @internal
 */
final class FactoryTest extends TestCase
{
    /** @var array<non-empty-string, string> */
    private static array $serviceAccount;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $privateKey)) {
            throw new RuntimeException('Unable to generate test RSA key');
        }

        self::$serviceAccount = [
            'type' => 'service_account',
            'project_id' => 'demo-project',
            'client_email' => 'test@demo-project.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ];
    }

    public function testItAppliesGuzzleConfigOptionsAndAllMiddlewareForms(): void
    {
        $sink = tempnam(sys_get_temp_dir(), 'fb-sink-');
        $this->assertIsString($sink);
        unlink($sink);

        $calls = [];
        $closureMiddleware = static function (callable $handler) use (&$calls): Closure {
            return static function (RequestInterface $request, array $options) use ($handler, &$calls) {
                $calls[] = 'closure';

                return $handler($request, $options);
            };
        };
        $arrayMiddleware = static function (callable $handler) use (&$calls): Closure {
            return static function (RequestInterface $request, array $options) use ($handler, &$calls) {
                $calls[] = 'array';

                return $handler($request, $options);
            };
        };
        $staticMiddleware = new class {
            public static bool $invoked = false;

            public static function handle(callable $handler): Closure
            {
                return static function (RequestInterface $request, ?array $options = null) use ($handler) {
                    self::$invoked = true;

                    return $handler($request, $options);
                };
            }
        };
        $staticMiddleware::$invoked = false;

        $invokableMiddleware = new class {
            public bool $invoked = false;

            public function __invoke(callable $handler): Closure
            {
                return function (RequestInterface $request, ?array $options = null) use ($handler) {
                    $this->invoked = true;

                    return $handler($request, $options);
                };
            }
        };

        $mock = new MockHandler([
            new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
            new Response(200, [], '"ok"'),
        ]);

        $options = HttpClientOptions::default()
            ->withGuzzleHandler($mock)
            ->withGuzzleConfigOption('sink', $sink)
            ->withGuzzleMiddleware($closureMiddleware)
            ->withGuzzleMiddlewares([
                ['middleware' => $arrayMiddleware, 'name' => 'named'],
                [$staticMiddleware::class, 'handle'],
                $invokableMiddleware,
            ]);

        try {
            $client = (new Factory())
                ->withServiceAccount(self::$serviceAccount)
                ->withHttpClientOptions($options)
                ->createApiClient();

            $response = $client->get('https://example.test/ping');
            $this->assertSame('"ok"', (string) $response->getBody());
            $this->assertFileExists($sink);
            $this->assertSame(['closure', 'array'], $calls);
            $this->assertTrue($staticMiddleware::$invoked);
            $this->assertTrue($invokableMiddleware->invoked);
        } finally {
            if (file_exists($sink)) {
                unlink($sink);
            }
        }
    }

    public function testBuilderConfigurationReachesCreatedServices(): void
    {
        $clock = FrozenClock::fromUTC();
        $cache = new InMemoryCache($clock);
        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        /** @var list<RequestInterface> $capturedRequests */
        $capturedRequests = [];
        $stack = HandlerStack::create(new MockHandler([
            // Cached OAuth token fetched once via AppCheck and shared across all services via authTokenCache
            new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
            // AppCheck listDebugTokens
            new Response(200, [], '{}'),
            // Database getValue
            new Response(200, [], 'null'),
            // Messaging sendAll
            new Response(200, [], '{"name":"projects/demo-project/messages/1"}'),
            // RemoteConfig publish
            new Response(200, ['ETag' => 'etag-1'], '{}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$capturedRequests): RequestInterface {
            $capturedRequests[] = $request;

            return $request;
        }));

        $factory = (new Factory())
            ->withServiceAccount(self::$serviceAccount)
            ->withProjectId('demo-project')
            ->withTenantId('demo-tenant')
            ->withDefaultStorageBucket('demo-bucket')
            ->withDefaultCache($cache)
            ->withVerifierCache($cache)
            ->withAuthTokenCache($cache)
            ->withKeySetCache($cache)
            ->withClock($clock)
            ->withEventDispatcher($dispatcher)
            ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack))
            ->withDatabaseAuthVariableOverride(['uid' => 'user-1']);

        $this->assertSame([], $factory->createAppCheck()->listDebugTokens('1:123:web:abc'));
        $this->assertNotSame([], $capturedRequests);
        $this->assertStringContainsString('projects/demo-project/apps/1:123:web:abc/debugTokens', (string) $capturedRequests[count($capturedRequests) - 1]->getUri());

        $db = $factory->createDatabase();
        $this->assertSame('https://demo-project.firebaseio.com/', (string) $db->getReference());
        $db->getReference('ping')->getValue();
        $this->assertStringContainsString('auth_variable_override', $capturedRequests[count($capturedRequests) - 1]->getUri()->getQuery());

        $this->assertSame('demo-bucket', $factory->createStorage()->getBucket()->name());

        $token = $factory->createAuth()->createCustomToken('user-1', [], 600);
        $this->assertSame('demo-tenant', $token->claims()->get('tenant_id'));
        $exp = $token->claims()->get('exp');
        $this->assertInstanceOf(DateTimeImmutable::class, $exp);
        $this->assertSame($clock->now()->getTimestamp() + 600, $exp->getTimestamp());

        $factory->createMessaging()->sendAll([CloudMessage::new()->withToken('tok')]);
        $factory->createRemoteConfig()->publish(Template::new());

        $this->assertCount(2, $dispatcher->events);
        $this->assertInstanceOf(MessagesSent::class, $dispatcher->events[0]);
        $this->assertInstanceOf(TemplatePublished::class, $dispatcher->events[1]);
    }

    public function testInvalidDatabaseUriAndProjectIdThrow(): void
    {
        try {
            (new Factory())->withDatabaseUri('   ');
            $this->fail('Expected InvalidArgumentException for empty database URI.');
        } catch (InvalidArgumentException) {
            // Expected
        }

        foreach (['INVALID_ID!', 'INVALID/valid-id', 'valid-id/INVALID'] as $invalidProjectId) {
            try {
                (new Factory())
                    ->withServiceAccount([...self::$serviceAccount, 'project_id' => $invalidProjectId])
                    ->createAuth();
                $this->fail('Expected InvalidArgumentException for project ID: '.$invalidProjectId);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($invalidProjectId, $e->getMessage());
            }
        }
    }

    public function testChangingProjectsDoesNotReuseDerivedDefaults(): void
    {
        $factory = (new Factory())->withServiceAccount(self::$serviceAccount);
        $this->assertSame('demo-project.firebaseio.com', $factory->createDatabase()->getReference()->getUri()->getHost());
        $this->assertSame('demo-project.appspot.com', $factory->createStorage()->getBucket()->name());

        $other = $factory->withProjectId('demo-other');
        $this->assertSame('demo-other.firebaseio.com', $other->createDatabase()->getReference()->getUri()->getHost());
        $this->assertSame('demo-other.appspot.com', $other->createStorage()->getBucket()->name());

        $account = [...self::$serviceAccount, 'project_id' => 'demo-new'];
        $replacement = $factory->withServiceAccount($account);
        $this->assertSame('demo-other.firebaseio.com', $other->withServiceAccount($account)->createDatabase()->getReference()->getUri()->getHost());
        $this->assertSame('demo-new.firebaseio.com', $replacement->createDatabase()->getReference()->getUri()->getHost());
    }

    public function testReplacingServiceAccountChangesTokenIssuerWithExplicitProject(): void
    {
        $factory = (new Factory())->withProjectId('demo-project')->withServiceAccount(self::$serviceAccount);
        $first = $factory->createAuth()->createCustomToken('user');
        $this->assertSame(self::$serviceAccount['client_email'], $first->claims()->get('iss'));

        $email = 'second@demo-project.iam.gserviceaccount.com';
        $other = $factory->withServiceAccount([...self::$serviceAccount, 'client_email' => $email]);
        $this->assertSame($email, $other->createAuth()->createCustomToken('user')->claims()->get('iss'));
    }

    public function testZeroEmulatorHostKeepsAuthAndRtdbInProduction(): void
    {
        $previousAuth = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $previousRtdb = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');

        /** @var list<RequestInterface> $capturedRequests */
        $capturedRequests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
            new Response(200, [], '{"users":[{"localId":"uid-1","createdAt":"1700000000000"}]}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$capturedRequests): RequestInterface {
            $capturedRequests[] = $request;

            return $request;
        }));

        try {
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', '0');
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', '0');

            $this->assertNull(Util::authEmulatorHost());
            $this->assertNull(Util::rtdbEmulatorHost());

            $factory = (new Factory())
                ->withServiceAccount(self::$serviceAccount)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack));

            $factory->createAuth()->getUser('uid-1');

            $this->assertCount(2, $capturedRequests);
            $this->assertSame('https', $capturedRequests[1]->getUri()->getScheme());
            $this->assertSame('identitytoolkit.googleapis.com', $capturedRequests[1]->getUri()->getHost());

            $this->assertSame('https://demo-project.firebaseio.com/', (string) $factory->createDatabase()->getReference());
        } finally {
            if ($previousAuth !== null) {
                Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $previousAuth);
            } else {
                Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
            }

            if ($previousRtdb !== null) {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $previousRtdb);
            } else {
                Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            }
        }
    }

    public function testInvalidServiceAccountThrowsInvalidArgumentException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not map type');

        (new Factory())->withServiceAccount(['type' => 'service_account']);
    }

    public function testInvalidServiceAccountDoesNotLeakCredentialsInException(): void
    {
        $marker = 'SECRET-PRIVATE-KEY-MARKER';
        $account = self::$serviceAccount;
        unset($account['project_id']);
        $account['private_key'] = $marker;

        try {
            (new Factory())->withServiceAccount($account);
            $this->fail('Expected InvalidArgumentException to be thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($marker, $e->getMessage());
        }

        try {
            (new Factory())->withServiceAccount([...self::$serviceAccount, 'private_key' => [$marker]]);
            $this->fail('Expected InvalidArgumentException to be thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($marker, $e->getMessage());
        }
    }

    public function testMapperCacheFailureDoesNotLeakCredentialsInExceptionTrace(): void
    {
        $marker = 'SECRET-PRIVATE-KEY-MARKER';
        $account = [...self::$serviceAccount, 'private_key' => $marker];
        $cachePath = tempnam(sys_get_temp_dir(), 'fb-valinor-cache-file-');
        $this->assertIsString($cachePath);

        try {
            (new Factory())
                ->withMapperCache(new FileSystemCache($cachePath))
                ->withServiceAccount($account);
            $this->fail('Expected RuntimeException to be thrown');
        } catch (RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($marker, $e->getMessage());
            $this->assertStringNotContainsString($marker, print_r($e->getTrace(), true));
        } finally {
            unlink($cachePath);
        }
    }

    public function testNormalizerCacheFailureDoesNotLeakCredentialsInExceptionTrace(): void
    {
        $marker = 'SECRET-PRIVATE-KEY-MARKER';
        $account = [...self::$serviceAccount, 'private_key' => $marker];
        $cachePath = tempnam(sys_get_temp_dir(), 'fb-valinor-normalizer-cache-file-');
        $this->assertIsString($cachePath);

        try {
            (new Factory())
                ->withNormalizerCache(new FileSystemCache($cachePath))
                ->withServiceAccount($account)
                ->createApiClient();
            $this->fail('Expected RuntimeException to be thrown');
        } catch (RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($marker, $e->getMessage());
            $this->assertStringNotContainsString($marker, print_r($e->getTrace(), true));
        } finally {
            unlink($cachePath);
        }
    }

    public function testServiceAccountSupportsCollidingKeysWithLastValueWinning(): void
    {
        $snakeFirst = [
            ...self::$serviceAccount,
            'projectId' => 'camel-wins',
            'extra_foo' => 'one',
            'extraFoo' => 'two',
        ];
        $camelFirst = [
            'projectId' => 'camel-loses',
            ...self::$serviceAccount,
            'extraFoo' => 'one',
            'extra_foo' => 'two',
        ];

        $this->assertSame(
            'camel-wins.firebaseio.com',
            (new Factory())->withServiceAccount($snakeFirst)->createDatabase()->getReference()->getUri()->getHost(),
        );
        $this->assertSame(
            self::$serviceAccount['project_id'].'.firebaseio.com',
            (new Factory())->withServiceAccount($camelFirst)->createDatabase()->getReference()->getUri()->getHost(),
        );
    }

    public function testServiceAccountIgnoresHyphenatedMetadataKeys(): void
    {
        /** @var list<RequestInterface> $capturedRequests */
        $capturedRequests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
            new Response(200, [], '"ok"'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$capturedRequests): RequestInterface {
            $capturedRequests[] = $request;

            return $request;
        }));

        $client = (new Factory())
            ->withServiceAccount([...self::$serviceAccount, 'quota-project-id' => 'other-project'])
            ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack))
            ->createApiClient();

        $this->assertSame('"ok"', (string) $client->get('https://example.test/ping')->getBody());
        $this->assertCount(2, $capturedRequests);
        $this->assertFalse($capturedRequests[1]->hasHeader('X-Goog-User-Project'));
    }

    public function testMapperAndNormalizerCachesAreUsed(): void
    {
        $suffix = uniqid('', true);
        $mapperCacheDir = sys_get_temp_dir().'/fb-valinor-mapper-cache-'.$suffix;
        $normalizerCacheDir = sys_get_temp_dir().'/fb-valinor-normalizer-cache-'.$suffix;
        $mapperCache = new FileSystemCache($mapperCacheDir);
        $normalizerCache = new FileSystemCache($normalizerCacheDir);

        try {
            $mock = new MockHandler([
                new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
                new Response(200, [], '"ok"'),
            ]);

            $client = (new Factory())
                ->withMapperCache($mapperCache)
                ->withNormalizerCache($normalizerCache)
                ->withServiceAccount(self::$serviceAccount)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($mock))
                ->createApiClient();

            $this->assertSame('"ok"', (string) $client->get('https://example.test/ping')->getBody());

            $mapperFiles = glob($mapperCacheDir.'/*');
            $normalizerFiles = glob($normalizerCacheDir.'/*');
            $this->assertIsArray($mapperFiles);
            $this->assertNotSame([], $mapperFiles);
            $this->assertIsArray($normalizerFiles);
            $this->assertNotSame([], $normalizerFiles);
        } finally {
            $mapperCache->clear();
            $normalizerCache->clear();
        }
    }

    public function testWithProjectIdAndWithTenantIdValidateInput(): void
    {
        foreach (['', 'INVALID_ID!', '../evil', "demo-project\n"] as $invalidProjectId) {
            try {
                (new Factory())->withProjectId($invalidProjectId);
                $this->fail('Expected InvalidArgumentException for project ID: '.$invalidProjectId);
            } catch (InvalidArgumentException) {
                // Expected
            }
        }

        foreach (['', '../other', 'a/b', 'a?b=1', 'a#b', "demo-tenant\n"] as $invalidTenantId) {
            try {
                (new Factory())->withTenantId($invalidTenantId);
                $this->fail('Expected InvalidArgumentException for tenant ID: '.$invalidTenantId);
            } catch (InvalidArgumentException) {
                // Expected
            }
        }

        $factory = (new Factory())
            ->withServiceAccount(self::$serviceAccount)
            ->withProjectId('demo-project')
            ->withTenantId('Tenant_123-abc');
        $this->assertSame('Tenant_123-abc', $factory->createAuth()->createCustomToken('uid-1')->claims()->get('tenant_id'));
    }

    public function testNonServiceAccountGoogleApplicationCredentialsFallThroughToAdcAndEnvProjectId(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $authorizedUserFile = tempnam(sys_get_temp_dir(), 'fb-adc-user-');
        $externalAccountFile = tempnam(sys_get_temp_dir(), 'fb-adc-ext-');
        $tokenFile = tempnam(sys_get_temp_dir(), 'fb-adc-tok-');
        $this->assertIsString($authorizedUserFile);
        $this->assertIsString($externalAccountFile);
        $this->assertIsString($tokenFile);

        file_put_contents($authorizedUserFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'test-client-id',
            'client_secret' => 'test-client-secret',
            'refresh_token' => 'test-refresh-token',
        ]));
        file_put_contents($tokenFile, 'external-subject-token');
        file_put_contents($externalAccountFile, Json::encode([
            'type' => 'external_account',
            'audience' => '//iam.googleapis.com/locations/global/workforcePools/pool-id/providers/provider-id',
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:jwt',
            'token_url' => 'https://sts.googleapis.com/v1/token',
            'credential_source' => [
                'file' => $tokenFile,
            ],
        ]));

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'adc-env-project');

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $authorizedUserFile);
            $userMock = new MockHandler([
                new Response(200, [], '{"access_token":"user-tok","expires_in":3600}'),
                new Response(200, [], '"ok"'),
            ]);
            $userClient = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($userMock))
                ->createApiClient();
            $this->assertSame('"ok"', (string) $userClient->get('https://example.test/ping')->getBody());

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $externalAccountFile);
            $extMock = new MockHandler([
                new Response(200, [], '{"access_token":"ext-tok","expires_in":3600}'),
                new Response(200, [], '"ok"'),
            ]);
            $extClient = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($extMock))
                ->createApiClient();
            $this->assertSame('"ok"', (string) $extClient->get('https://example.test/ping')->getBody());
            $this->assertSame('adc-env-project.firebaseio.com', (new Factory())->createDatabase()->getReference()->getUri()->getHost());
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($authorizedUserFile);
            unlink($externalAccountFile);
            unlink($tokenFile);
        }
    }

    public function testEmulatorModeSkipsCredentialDiscoveryForAuthAndDatabase(): void
    {
        $previousAuth = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $previousRtdb = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        try {
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', 'localhost:9099');
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', 'localhost:9000');
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', 'credentials-must-not-be-used');
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'demo-emulator-project');

            $authMock = new MockHandler([
                new Response(200, [], '{"users":[{"localId":"uid-1","createdAt":"1700000000000"}]}'),
            ]);
            $auth = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($authMock))
                ->createAuth();
            $this->assertSame('uid-1', $auth->getUser('uid-1')->uid);

            $explicitSaAuth = (new Factory())
                ->withServiceAccount(self::$serviceAccount)
                ->createAuth();
            $this->assertSame(
                self::$serviceAccount['client_email'],
                $explicitSaAuth->createCustomToken('uid-1')->claims()->get('iss'),
            );

            $db = (new Factory())->createDatabase();
            $this->assertSame('https://demo-emulator-project.firebaseio.com/', (string) $db->getReference());
        } finally {
            if ($previousAuth !== null) {
                Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $previousAuth);
            } else {
                Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
            }

            if ($previousRtdb !== null) {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $previousRtdb);
            } else {
                Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            }

            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }
        }
    }

    public function testMalformedEmulatorHostsThrowWithoutSendingProductionRequests(): void
    {
        $previousAuth = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $previousRtdb = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');

        /** @var list<RequestInterface> $capturedRequests */
        $capturedRequests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"tok","expires_in":3600}'),
            new Response(200, [], 'null'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$capturedRequests): RequestInterface {
            $capturedRequests[] = $request;

            return $request;
        }));

        try {
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', 'http://localhost:9000');

            try {
                (new Factory())
                    ->withServiceAccount(self::$serviceAccount)
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack))
                    ->createDatabase();
                $this->fail('Expected InvalidArgumentException for malformed RTDB emulator host.');
            } catch (InvalidArgumentException) {
                // Expected
            }

            Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', 'http://localhost:9099');

            try {
                (new Factory())
                    ->withServiceAccount(self::$serviceAccount)
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack))
                    ->createAuth();
                $this->fail('Expected InvalidArgumentException for malformed Auth emulator host.');
            } catch (InvalidArgumentException) {
                // Expected
            }
        } finally {
            $this->assertSame([], $capturedRequests);

            if ($previousAuth !== null) {
                Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $previousAuth);
            } else {
                Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
            }

            if ($previousRtdb !== null) {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $previousRtdb);
            } else {
                Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            }
        }
    }

    public function testInvalidOrUnsupportedGoogleApplicationCredentialsThrowInsteadOfFallingBack(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $emptyFile = tempnam(sys_get_temp_dir(), 'fb-empty-creds-');
        $unsupportedFile = tempnam(sys_get_temp_dir(), 'fb-unsupported-creds-');
        $this->assertIsString($emptyFile);
        $this->assertIsString($unsupportedFile);

        file_put_contents($emptyFile, '{}');
        file_put_contents($unsupportedFile, '{"type":"unsupported_type"}');

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'demo-project');

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $emptyFile);
            try {
                (new Factory())->createApiClient();
                $this->fail('Expected InvalidArgumentException for empty credentials file.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('type', $e->getMessage());
            }

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $unsupportedFile);
            try {
                (new Factory())->createApiClient();
                $this->fail('Expected InvalidArgumentException for unsupported credential type.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('unsupported_type', $e->getMessage());
            }
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($emptyFile);
            unlink($unsupportedFile);
        }
    }

    public function testAuthorizedUserCredentialsDoNotReuseCachedTokensAcrossDifferentRefreshTokens(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $firstUserFile = tempnam(sys_get_temp_dir(), 'fb-user-a-');
        $secondUserFile = tempnam(sys_get_temp_dir(), 'fb-user-b-');
        $this->assertIsString($firstUserFile);
        $this->assertIsString($secondUserFile);

        file_put_contents($firstUserFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'shared-client-id',
            'client_secret' => 'shared-client-secret',
            'refresh_token' => 'refresh-token-user-a',
        ]));
        file_put_contents($secondUserFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'shared-client-id',
            'client_secret' => 'shared-client-secret',
            'refresh_token' => 'refresh-token-user-b',
        ]));

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'shared-project');
            $sharedCache = new InMemoryCache(FrozenClock::fromUTC());

            /** @var list<RequestInterface> $firstRequests */
            $firstRequests = [];
            $firstStack = HandlerStack::create(new MockHandler([
                new Response(200, [], '{"access_token":"token-user-a","expires_in":3600}'),
                new Response(200, [], '"ok-a"'),
            ]));
            $firstStack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$firstRequests): RequestInterface {
                $firstRequests[] = $request;

                return $request;
            }));

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $firstUserFile);
            $firstClient = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($firstStack))
                ->createApiClient();
            $this->assertSame('"ok-a"', (string) $firstClient->get('https://example.test/ping')->getBody());
            $this->assertCount(2, $firstRequests);
            $this->assertSame('Bearer token-user-a', $firstRequests[1]->getHeaderLine('Authorization'));

            /** @var list<RequestInterface> $secondRequests */
            $secondRequests = [];
            $secondStack = HandlerStack::create(new MockHandler([
                new Response(200, [], '{"access_token":"token-user-b","expires_in":3600}'),
                new Response(200, [], '"ok-b"'),
            ]));
            $secondStack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$secondRequests): RequestInterface {
                $secondRequests[] = $request;

                return $request;
            }));

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $secondUserFile);
            $secondClient = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($secondStack))
                ->createApiClient();
            $this->assertSame('"ok-b"', (string) $secondClient->get('https://example.test/ping')->getBody());
            $this->assertCount(2, $secondRequests);
            $this->assertSame('Bearer token-user-b', $secondRequests[1]->getHeaderLine('Authorization'));
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($firstUserFile);
            unlink($secondUserFile);
        }
    }

    public function testEmulatorModePreservesValidCredentialsAndDoesNotPolluteProductionProjectDiscovery(): void
    {
        $previousAuth = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $previousRtdb = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $saFile = tempnam(sys_get_temp_dir(), 'fb-sa-cred-');
        $this->assertIsString($saFile);
        file_put_contents($saFile, Json::encode([...self::$serviceAccount, 'project_id' => 'demo-credential']));

        try {
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', 'localhost:9099');
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', 'localhost:9000');
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $saFile);
            Util::rmenv('GOOGLE_CLOUD_PROJECT');

            // Valid GOOGLE_APPLICATION_CREDENTIALS still supplies project ID and custom token signing in emulator mode
            $auth = (new Factory())->createAuth();
            $this->assertSame(
                self::$serviceAccount['client_email'],
                $auth->createCustomToken('uid-1')->claims()->get('iss'),
            );
            $this->assertSame('demo-credential.firebaseio.com', (new Factory())->createDatabase()->getReference()->getUri()->getHost());

            // Auth emulator initialization must not pollute production project discovery in either creation order
            Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'demo-env');

            $authFirst = new Factory();
            $authFirst->createAuth();
            $this->assertSame('demo-credential.firebaseio.com', $authFirst->createDatabase()->getReference()->getUri()->getHost());

            $dbFirst = new Factory();
            $this->assertSame('demo-credential.firebaseio.com', $dbFirst->createDatabase()->getReference()->getUri()->getHost());
            $dbFirst->createAuth();

            // Even when emulator Auth falls back to GOOGLE_CLOUD_PROJECT, discoveredProjectId stays unpolluted
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', 'credentials-must-not-be-used');
            $fallbackFactory = new Factory();
            $fallbackFactory->createAuth();
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $saFile);
            $this->assertSame('demo-credential.firebaseio.com', $fallbackFactory->createDatabase()->getReference()->getUri()->getHost());

            // Service account with invalid project_id falls back to GOOGLE_CLOUD_PROJECT in both emulators
            $invalidProjectSaFile = tempnam(sys_get_temp_dir(), 'fb-sa-invalid-proj-');
            $this->assertIsString($invalidProjectSaFile);
            file_put_contents($invalidProjectSaFile, Json::encode([...self::$serviceAccount, 'project_id' => 'invalid/id']));

            try {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', 'localhost:9000');
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $invalidProjectSaFile);
                Util::putenv('GOOGLE_CLOUD_PROJECT', 'demo-env');

                (new Factory())->createAuth();
                $this->assertSame('demo-env.firebaseio.com', (new Factory())->createDatabase()->getReference()->getUri()->getHost());
            } finally {
                unlink($invalidProjectSaFile);
            }
        } finally {
            if ($previousAuth !== null) {
                Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $previousAuth);
            } else {
                Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
            }

            if ($previousRtdb !== null) {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $previousRtdb);
            } else {
                Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            }

            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($saFile);
        }
    }

    public function testServiceAccountJsonWithLeadingWhitespaceIsAcceptedAndInvalidJsonDoesNotLeak(): void
    {
        $json = "  \n".Json::encode(self::$serviceAccount);
        $factory = (new Factory())->withServiceAccount($json);
        $this->assertSame('demo-project.firebaseio.com', $factory->createDatabase()->getReference()->getUri()->getHost());

        $marker = 'SECRET-PRIVATE-KEY-MARKER';
        $malformed = "  {\"type\":\"service_account\",\"private_key\":\"{$marker}\"";

        try {
            (new Factory())->withServiceAccount($malformed);
            $this->fail('Expected InvalidArgumentException to be thrown');
        } catch (InvalidArgumentException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString($marker, $e->getMessage());
            $this->assertStringNotContainsString($marker, print_r($e->getTrace(), true));
        }
    }

    public function testAdcCredentialsUseSingleEnvSourceAndBindCachePartitionToInitializedCredentials(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $userAFile = tempnam(sys_get_temp_dir(), 'fb-env-a-');
        $userBFile = tempnam(sys_get_temp_dir(), 'fb-env-b-');
        $this->assertIsString($userAFile);
        $this->assertIsString($userBFile);

        file_put_contents($userAFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'shared-client-id',
            'client_secret' => 'shared-client-secret',
            'refresh_token' => 'refresh-token-a',
        ]));
        file_put_contents($userBFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'shared-client-id',
            'client_secret' => 'shared-client-secret',
            'refresh_token' => 'refresh-token-b',
        ]));

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'shared-project');
            $sharedCache = new InMemoryCache(FrozenClock::fromUTC());

            // Put user A in $_SERVER and user B in process env: credentials and cache partition must both use A
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $userBFile);
            $_SERVER['GOOGLE_APPLICATION_CREDENTIALS'] = $userAFile;

            /** @var list<RequestInterface> $requestsA */
            $requestsA = [];
            $stackA = HandlerStack::create(new MockHandler([
                new Response(200, [], '{"access_token":"token-a","expires_in":3600}'),
                new Response(200, [], '"ok-a"'),
            ]));
            $stackA->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requestsA): RequestInterface {
                $requestsA[] = $request;

                return $request;
            }));

            $factoryA = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stackA));
            $this->assertSame('"ok-a"', (string) $factoryA->createApiClient()->get('https://example.test/ping')->getBody());
            $this->assertStringContainsString('refresh-token-a', (string) $requestsA[0]->getBody());

            // Populate cache for user B via a separate factory
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $userBFile);
            $stackB = HandlerStack::create(new MockHandler([
                new Response(200, [], '{"access_token":"token-b","expires_in":3600}'),
                new Response(200, [], '"ok-b"'),
            ]));
            $factoryB = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stackB));
            $this->assertSame('"ok-b"', (string) $factoryB->createApiClient()->get('https://example.test/ping')->getBody());

            // Calling createAppCheck() on factoryA after env switched to a service account must not mix credentials
            $saFile = tempnam(sys_get_temp_dir(), 'fb-switch-sa-');
            $this->assertIsString($saFile);
            file_put_contents($saFile, Json::encode(self::$serviceAccount));

            try {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $saFile);
                $factoryA->createAppCheck();
                $this->fail('Expected RuntimeException when creating AppCheck after ADC initialization.');
            } catch (FirebaseRuntimeException) {
                // Expected
            } finally {
                unlink($saFile);
            }

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $userBFile);

            /** @var list<RequestInterface> $followUpRequests */
            $followUpRequests = [];
            $followUpStack = HandlerStack::create(new MockHandler([
                new Response(200, [], '"ok-a-cached"'),
            ]));
            $followUpStack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$followUpRequests): RequestInterface {
                $followUpRequests[] = $request;

                return $request;
            }));

            $this->assertSame(
                '"ok-a-cached"',
                (string) $factoryA
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($followUpStack))
                    ->createApiClient()
                    ->get('https://example.test/ping')
                    ->getBody(),
            );
            $this->assertCount(1, $followUpRequests);
            $this->assertSame('Bearer token-a', $followUpRequests[0]->getHeaderLine('Authorization'));
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($userAFile);
            unlink($userBFile);
        }
    }

    public function testExternalAccountCredentialsIsolateCachesAndHonorGoogleCloudProject(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $extAFile = tempnam(sys_get_temp_dir(), 'fb-ext-a-');
        $extBFile = tempnam(sys_get_temp_dir(), 'fb-ext-b-');
        $this->assertIsString($extAFile);
        $this->assertIsString($extBFile);

        $baseExternalAccount = [
            'type' => 'external_account',
            'audience' => '//iam.googleapis.com/projects/123456789/locations/global/workloadIdentityPools/pool-id/providers/provider-id',
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:jwt',
            'token_url' => 'https://sts.googleapis.com/v1/token',
        ];
        file_put_contents($extAFile, Json::encode([
            ...$baseExternalAccount,
            'credential_source' => [
                'url' => 'https://metadata.test/token',
                'headers' => ['Authorization' => 'Bearer subj-a'],
            ],
        ]));
        file_put_contents($extBFile, Json::encode([
            ...$baseExternalAccount,
            'credential_source' => [
                'url' => 'https://metadata.test/token',
                'headers' => ['Authorization' => 'Bearer subj-b'],
            ],
        ]));

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'wip-env-project');
            $sharedCache = new InMemoryCache(FrozenClock::fromUTC());

            // Workload identity pool external_account honors GOOGLE_CLOUD_PROJECT without Resource Manager HTTP lookup
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $extAFile);
            $this->assertSame('wip-env-project.firebaseio.com', (new Factory())->createDatabase()->getReference()->getUri()->getHost());

            /** @var list<RequestInterface> $requestsA */
            $requestsA = [];
            $stackA = HandlerStack::create(new MockHandler([
                new Response(200, [], 'subject-token-a'),
                new Response(200, [], '{"access_token":"sts-token-a","expires_in":3600}'),
                new Response(200, [], '"ok-a"'),
            ]));
            $stackA->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requestsA): RequestInterface {
                $requestsA[] = $request;

                return $request;
            }));

            $clientA = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stackA))
                ->createApiClient();
            $this->assertSame('"ok-a"', (string) $clientA->get('https://example.test/ping')->getBody());
            $this->assertSame('Bearer sts-token-a', $requestsA[2]->getHeaderLine('Authorization'));

            /** @var list<RequestInterface> $requestsB */
            $requestsB = [];
            $stackB = HandlerStack::create(new MockHandler([
                new Response(200, [], 'subject-token-b'),
                new Response(200, [], '{"access_token":"sts-token-b","expires_in":3600}'),
                new Response(200, [], '"ok-b"'),
            ]));
            $stackB->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requestsB): RequestInterface {
                $requestsB[] = $request;

                return $request;
            }));

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $extBFile);
            $clientB = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stackB))
                ->createApiClient();
            $this->assertSame('"ok-b"', (string) $clientB->get('https://example.test/ping')->getBody());
            $this->assertCount(3, $requestsB);
            $this->assertSame('Bearer subj-b', $requestsB[0]->getHeaderLine('Authorization'));
            $this->assertSame('Bearer sts-token-b', $requestsB[2]->getHeaderLine('Authorization'));

            // Two workloads sharing identical external_account JSON and a shared cache must still fetch distinct tokens
            /** @var list<RequestInterface> $requestsSameJson */
            $requestsSameJson = [];
            $stackSameJson = HandlerStack::create(new MockHandler([
                new Response(200, [], 'subject-token-pod-2'),
                new Response(200, [], '{"access_token":"sts-token-pod-2","expires_in":3600}'),
                new Response(200, [], '"ok-pod-2"'),
            ]));
            $stackSameJson->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requestsSameJson): RequestInterface {
                $requestsSameJson[] = $request;

                return $request;
            }));

            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $extAFile);
            $clientPod2 = (new Factory())
                ->withAuthTokenCache($sharedCache)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stackSameJson))
                ->createApiClient();
            $this->assertSame('"ok-pod-2"', (string) $clientPod2->get('https://example.test/ping')->getBody());
            $this->assertCount(3, $requestsSameJson);
            $this->assertSame('Bearer sts-token-pod-2', $requestsSameJson[2]->getHeaderLine('Authorization'));

            // Impersonated service accounts backed by external_account JSON must also isolate shared caches
            $impersonatedFile = tempnam(sys_get_temp_dir(), 'fb-imp-ext-');
            $this->assertIsString($impersonatedFile);
            file_put_contents($impersonatedFile, Json::encode([
                'type' => 'impersonated_service_account',
                'service_account_impersonation_url' => 'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/target@demo.iam.gserviceaccount.com:generateAccessToken',
                'source_credentials' => [
                    ...$baseExternalAccount,
                    'credential_source' => [
                        'url' => 'https://metadata.test/token',
                    ],
                ],
            ]));

            try {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $impersonatedFile);

                $impStack1 = HandlerStack::create(new MockHandler([
                    new Response(200, [], 'imp-subject-1'),
                    new Response(200, [], '{"access_token":"imp-sts-1","expires_in":3600}'),
                    new Response(200, [], '{"accessToken":"imp-sa-token-1","expireTime":"2099-01-01T00:00:00Z"}'),
                    new Response(200, [], '"imp-ok-1"'),
                ]));
                $impClient1 = (new Factory())
                    ->withAuthTokenCache($sharedCache)
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($impStack1))
                    ->createApiClient();
                $this->assertSame('"imp-ok-1"', (string) $impClient1->get('https://example.test/ping')->getBody());

                /** @var list<RequestInterface> $impRequests2 */
                $impRequests2 = [];
                $impStack2 = HandlerStack::create(new MockHandler([
                    new Response(200, [], 'imp-subject-2'),
                    new Response(200, [], '{"access_token":"imp-sts-2","expires_in":3600}'),
                    new Response(200, [], '{"accessToken":"imp-sa-token-2","expireTime":"2099-01-01T00:00:00Z"}'),
                    new Response(200, [], '"imp-ok-2"'),
                ]));
                $impStack2->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$impRequests2): RequestInterface {
                    $impRequests2[] = $request;

                    return $request;
                }));
                $impClient2 = (new Factory())
                    ->withAuthTokenCache($sharedCache)
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($impStack2))
                    ->createApiClient();
                $this->assertSame('"imp-ok-2"', (string) $impClient2->get('https://example.test/ping')->getBody());
                $this->assertCount(4, $impRequests2);
                $this->assertSame('Bearer imp-sa-token-2', $impRequests2[3]->getHeaderLine('Authorization'));
            } finally {
                unlink($impersonatedFile);
            }
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($extAFile);
            unlink($extBFile);
        }
    }

    public function testAuthorizedUserTokenRefreshFailureDoesNotLeakSecrets(): void
    {
        $previousCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');
        $previousProject = Util::getenv('GOOGLE_CLOUD_PROJECT');

        $clientSecret = 'SECRET-OAUTH-CLIENT-SECRET';
        $refreshToken = 'SECRET-OAUTH-REFRESH-TOKEN';
        $overrideSecret = 'SECRET-DB-OVERRIDE-ON-OAUTH-FAIL';
        $userFile = tempnam(sys_get_temp_dir(), 'fb-oauth-fail-');
        $this->assertIsString($userFile);

        file_put_contents($userFile, Json::encode([
            'type' => 'authorized_user',
            'client_id' => 'test-client-id',
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
        ]));

        try {
            Util::putenv('GOOGLE_CLOUD_PROJECT', 'demo-project');
            Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $userFile);

            /** @var list<array<string, mixed>> $history */
            $history = [];
            $stack = HandlerStack::create(new MockHandler([
                new Response(400, [], '{"error":"invalid_grant","error_description":"'.$refreshToken.'"}'),
            ]));
            $stack->push(Middleware::history($history));

            $database = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($stack))
                ->withDatabaseAuthVariableOverride(['uid' => $overrideSecret])
                ->createDatabase();

            try {
                $database->getReference('ping')->getValue();
                $this->fail('Expected DatabaseError on OAuth token refresh failure.');
            } catch (DatabaseError $e) {
                $previous = $e->getPrevious();
                $this->assertInstanceOf(ClientException::class, $previous);
                $this->assertNull($previous->getPrevious());
                $this->assertSame('Unable to fetch OAuth access token.', $e->getMessage());
                $this->assertSame(400, $e->getCode());
                $this->assertSame(400, $previous->getCode());

                $dump = $e->getMessage().print_r($e->getTrace(), true).$previous->getMessage().print_r($previous->getTrace(), true);
                $this->assertStringNotContainsString($clientSecret, $dump);
                $this->assertStringNotContainsString($refreshToken, $dump);
                $this->assertStringNotContainsString($overrideSecret, $dump);
                $this->assertCount(1, $history);
            }

            // OAuth 403 preserves PermissionDenied classification and 403 status code without leaking secrets
            $forbiddenStack = HandlerStack::create(new MockHandler([
                new Response(403, [], '{"error":"access_denied","error_description":"'.$refreshToken.'"}'),
            ]));
            $forbiddenDb = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($forbiddenStack))
                ->withDatabaseAuthVariableOverride(['uid' => $overrideSecret])
                ->createDatabase();

            try {
                $forbiddenDb->getReference('ping')->getValue();
                $this->fail('Expected DatabasePermissionDenied on OAuth 403 failure.');
            } catch (DatabasePermissionDenied $e) {
                $this->assertSame(403, $e->getCode());
                $this->assertSame('Unable to fetch OAuth access token.', $e->getMessage());
                $this->assertStringNotContainsString($refreshToken, $e->getMessage());
                $this->assertStringNotContainsString($overrideSecret, print_r($e->getTrace(), true));
            }

            // OAuth 403 with Google RPC error.status preserves RemoteConfig PermissionDenied without leaking secrets
            $rcForbiddenStack = HandlerStack::create(new MockHandler([
                new Response(403, [], '{"error":{"code":403,"message":"'.$refreshToken.'","status":"PERMISSION_DENIED"}}'),
            ]));
            $rc = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($rcForbiddenStack))
                ->createRemoteConfig();

            try {
                $rc->get();
                $this->fail('Expected RemoteConfigPermissionDenied on OAuth 403 with PERMISSION_DENIED status.');
            } catch (RemoteConfigPermissionDenied $e) {
                $this->assertSame(403, $e->getCode());
                $this->assertSame('Unable to fetch OAuth access token.', $e->getMessage());
                $this->assertStringNotContainsString($refreshToken, $e->getMessage());
            }

            // OAuth 429 preserves valid Retry-After header and drops malformed/secret-bearing values
            $clock = FrozenClock::fromUTC();
            $retryStack = HandlerStack::create(new MockHandler([
                new Response(429, ['Retry-After' => ' 120 '], '{"error":{"message":"'.$refreshToken.'"}}'),
            ]));
            $messaging = (new Factory())
                ->withClock($clock)
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($retryStack))
                ->createMessaging();

            try {
                $messaging->send(CloudMessage::new()->withTopic('news'));
                $this->fail('Expected MessagingQuotaExceeded on OAuth 429 with Retry-After.');
            } catch (MessagingQuotaExceeded $e) {
                $this->assertInstanceOf(DateTimeImmutable::class, $e->retryAfter());
                $this->assertSame($clock->now()->modify('+120 seconds')->getTimestamp(), $e->retryAfter()->getTimestamp());
                $this->assertStringNotContainsString($refreshToken, $e->getMessage());
            }

            foreach ([
                '120; secret='.$refreshToken,
                $refreshToken.' 120',
            ] as $invalidRetryAfter) {
                $invalidRetryStack = HandlerStack::create(new MockHandler([
                    new Response(429, ['Retry-After' => $invalidRetryAfter], '{"error":{"message":"'.$refreshToken.'"}}'),
                ]));
                $invalidRetryMessaging = (new Factory())
                    ->withClock($clock)
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($invalidRetryStack))
                    ->createMessaging();

                try {
                    $invalidRetryMessaging->send(CloudMessage::new()->withTopic('news'));
                    $this->fail('Expected MessagingQuotaExceeded on OAuth 429 with invalid Retry-After.');
                } catch (MessagingQuotaExceeded $e) {
                    $this->assertNull($e->retryAfter());
                    $this->assertStringNotContainsString($refreshToken, $e->getMessage().print_r($e->getTrace(), true));
                }
            }

            // OAuth connection failure preserves ApiConnectionFailed classification and strips path/query/userinfo
            $connectStack = HandlerStack::create(new MockHandler([
                new ConnectException(
                    'Failed connecting with '.$refreshToken,
                    new Request('POST', 'https://user:'.$clientSecret.'@metadata.test/tokens/'.$refreshToken.'?secret='.$clientSecret, ['Authorization' => 'Basic '.$clientSecret], 'refresh_token='.$refreshToken),
                ),
            ]));
            $connectDb = (new Factory())
                ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleHandler($connectStack))
                ->withDatabaseAuthVariableOverride(['uid' => $overrideSecret])
                ->createDatabase();

            try {
                $connectDb->getReference('ping')->getValue();
                $this->fail('Expected DatabaseApiConnectionFailed on OAuth connection failure.');
            } catch (DatabaseApiConnectionFailed $e) {
                $previous = $e->getPrevious();
                $this->assertInstanceOf(ConnectException::class, $previous);
                $this->assertNull($previous->getPrevious());
                $this->assertSame('https://metadata.test', (string) $previous->getRequest()->getUri());

                $dump = $e->getMessage().print_r($e->getTrace(), true).$previous->getMessage().print_r($previous->getTrace(), true).$previous->getRequest()->getUri().$previous->getRequest()->getBody();
                $this->assertStringNotContainsString($clientSecret, $dump);
                $this->assertStringNotContainsString($refreshToken, $dump);
                $this->assertStringNotContainsString($overrideSecret, $dump);
            }

            // Invalid ADC constructor configuration does not echo sensitive token URLs
            $badUrlSecret = 'SECRET-TOKEN-URL-KEY';
            $badExternalFile = tempnam(sys_get_temp_dir(), 'fb-bad-ext-');
            $this->assertIsString($badExternalFile);
            file_put_contents($badExternalFile, Json::encode([
                'type' => 'external_account',
                'audience' => '//iam.googleapis.com/locations/global/workforcePools/pool/providers/provider',
                'subject_token_type' => 'urn:ietf:params:oauth:token-type:jwt',
                'token_url' => sprintf('%s:%d/tokens/%s?key=%s', 'https://example.com', 99999, $badUrlSecret, $badUrlSecret),
                'credential_source' => ['url' => 'https://metadata.test/token'],
            ]));

            try {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $badExternalFile);
                (new Factory())->createApiClient();
                $this->fail('Expected InvalidArgumentException for invalid ADC token_url.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Invalid GOOGLE_APPLICATION_CREDENTIALS configuration.', $e->getMessage());
                $this->assertStringNotContainsString($badUrlSecret, $e->getMessage());
            } finally {
                unlink($badExternalFile);
            }
        } finally {
            if ($previousCredentials !== null) {
                Util::putenv('GOOGLE_APPLICATION_CREDENTIALS', $previousCredentials);
            } else {
                Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
            }

            if ($previousProject !== null) {
                Util::putenv('GOOGLE_CLOUD_PROJECT', $previousProject);
            } else {
                Util::rmenv('GOOGLE_CLOUD_PROJECT');
            }

            unlink($userFile);
        }
    }

    public function testDatabaseAuthVariableOverrideEncodingFailureDoesNotLeakClaimsThroughDatabaseClient(): void
    {
        $previousRtdb = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');
        $secret = 'SECRET-DB-OVERRIDE-CLAIM';
        $passthroughMiddleware = static fn(callable $handler): Closure => static fn(RequestInterface $request, array $options) => $handler($request, $options);
        $makeThrowing = static fn(Throwable $error): JsonSerializable => new readonly class($error) implements JsonSerializable {
            public function __construct(private Throwable $error)
            {
            }

            public function jsonSerialize(): mixed
            {
                throw $this->error;
            }
        };

        try {
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', 'localhost:9000');

            foreach ([
                ['uid' => $secret, 'invalid' => "\xB1\x31"],
                ['uid' => $secret, 'broken' => $makeThrowing(new RuntimeException('Serialization failed for '.$secret))],
                ['uid' => $secret, 'broken' => $makeThrowing(new UnexpectedValueException('Unexpected value '.$secret))],
                ['uid' => $secret, 'broken' => $makeThrowing(new JsonException('JSON failed '.$secret))],
            ] as $override) {
                $database = (new Factory())
                    ->withProjectId('demo-project')
                    ->withHttpClientOptions(HttpClientOptions::default()->withGuzzleMiddleware($passthroughMiddleware))
                    ->withDatabaseAuthVariableOverride($override)
                    ->createDatabase();

                try {
                    $database->getReference('test')->getValue();
                    $this->fail('Expected DatabaseError to be thrown.');
                } catch (DatabaseError $e) {
                    $this->assertStringNotContainsString($secret, $e->getMessage());
                    $this->assertStringNotContainsString($secret, print_r($e->getTrace(), true));

                    $previous = $e->getPrevious();
                    if ($previous instanceof Throwable) {
                        $this->assertStringNotContainsString($secret, $previous->getMessage());
                        $this->assertStringNotContainsString($secret, print_r($previous->getTrace(), true));
                    }
                }
            }
        } finally {
            if ($previousRtdb !== null) {
                Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $previousRtdb);
            } else {
                Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
            }
        }
    }
}

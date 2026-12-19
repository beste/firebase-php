<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Cache\InMemoryCache;
use Beste\Clock\FrozenClock;
use Closure;
use CuyZ\Valinor\Cache\FileSystemCache;
use DateTimeImmutable;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Exception\InvalidArgumentException;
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

use function count;
use function file_exists;
use function glob;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function print_r;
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
}

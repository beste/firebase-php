<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Cache\InMemoryCache;
use Beste\Clock\SystemClock;
use Beste\Clock\WrappingClock;
use CuyZ\Valinor\Mapper\MappingError;
use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\Normalizer\Format;
use CuyZ\Valinor\NormalizerBuilder;
use Firebase\JWT\CachedKeySet;
use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\FetchAuthTokenCache;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use Google\Auth\Middleware\AuthTokenMiddleware;
use Google\Auth\ProjectIdProviderInterface;
use Google\Auth\SignBlobInterface;
use Google\Cloud\Storage\StorageClient;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Utils as GuzzleUtils;
use Kreait\Firebase\AppCheck\AppCheckTokenGenerator;
use Kreait\Firebase\AppCheck\AppCheckTokenVerifier;
use Kreait\Firebase\Auth\ApiClient;
use Kreait\Firebase\Auth\CustomTokenViaGoogleCredentials;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Exception\AppCheckApiExceptionConverter;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Exception\DatabaseApiExceptionConverter;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Exception\RemoteConfigApiExceptionConverter;
use Kreait\Firebase\Exception\RuntimeException;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\Http\HttpClientOptions;
use Kreait\Firebase\Http\Middleware;
use Kreait\Firebase\JWT\IdTokenVerifier;
use Kreait\Firebase\JWT\SessionCookieVerifier;
use Kreait\Firebase\Messaging\AppInstanceApiClient;
use Kreait\Firebase\Messaging\RequestFactory;
use Kreait\Firebase\Valinor\Source;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;
use Throwable;

use function array_filter;
use function assert;
use function implode;
use function is_array;
use function lcfirst;
use function sprintf;
use function str_replace;
use function trim;
use function ucwords;

use const PHP_EOL;

final class Factory
{
    public const array API_CLIENT_SCOPES = [
        'https://www.googleapis.com/auth/iam',
        'https://www.googleapis.com/auth/cloud-platform',
        'https://www.googleapis.com/auth/firebase',
        'https://www.googleapis.com/auth/firebase.database',
        'https://www.googleapis.com/auth/firebase.messaging',
        'https://www.googleapis.com/auth/firebase.remoteconfig',
        'https://www.googleapis.com/auth/userinfo.email',
        'https://www.googleapis.com/auth/securetoken',
    ];

    /**
     * @var non-empty-string|null
     */
    private ?string $databaseUrl = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $defaultStorageBucket = null;

    private ?ServiceAccount $serviceAccount = null;

    private ?FetchAuthTokenInterface $googleAuthTokenCredentials = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $projectId = null;

    /** @var non-empty-string|null */
    private ?string $discoveredProjectId = null;

    private CacheItemPoolInterface $defaultCache;

    private ?CacheItemPoolInterface $verifierCache = null;

    private ?CacheItemPoolInterface $authTokenCache = null;

    private ?CacheItemPoolInterface $keySetCache = null;

    private ClockInterface $clock;

    /**
     * @var callable|null
     */
    private $databaseAuthVariableOverrideMiddleware;

    /**
     * @var non-empty-string|null
     */
    private ?string $tenantId = null;

    private HttpFactory $httpFactory;

    private HttpClientOptions $httpClientOptions;

    private ErrorResponseParser $errorResponseParser;

    private ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @var array<non-empty-string, mixed>
     */
    private array $firestoreClientConfig = [];

    private mixed $mapperCache = null;

    private mixed $normalizerCache = null;

    public function __construct()
    {
        $this->clock = SystemClock::create();

        $this->defaultCache = new InMemoryCache($this->clock);
        $this->httpFactory = new HttpFactory();
        $this->httpClientOptions = HttpClientOptions::default();
        $this->errorResponseParser = new ErrorResponseParser();
    }

    /**
     * @param string|array<mixed> $value
     *
     * @throws InvalidArgumentException
     */
    public function withServiceAccount(#[SensitiveParameter] string|array $value): self
    {
        $serviceAccount = $this->mapServiceAccount($value);

        $factory = clone $this;
        $factory->serviceAccount = $serviceAccount;
        $factory->googleAuthTokenCredentials = null;
        $factory->discoveredProjectId = null;

        return $factory;
    }

    /**
     * @param non-empty-string $projectId
     */
    public function withProjectId(string $projectId): self
    {
        $factory = clone $this;
        $factory->projectId = $projectId;
        $factory->discoveredProjectId = null;

        return $factory;
    }

    /**
     * @param non-empty-string $tenantId
     */
    public function withTenantId(string $tenantId): self
    {
        $factory = clone $this;
        $factory->tenantId = $tenantId;

        return $factory;
    }

    /**
     * @param UriInterface|non-empty-string $uri
     */
    public function withDatabaseUri(UriInterface|string $uri): self
    {
        $url = trim($uri instanceof UriInterface ? $uri->__toString() : $uri);

        if ($url === '') {
            throw new InvalidArgumentException('The database URI cannot be empty');
        }

        $factory = clone $this;
        $factory->databaseUrl = $url;

        return $factory;
    }

    /**
     * The object to use as the `auth` variable in your Realtime Database Rules
     * when the Admin SDK reads from or writes to the Realtime Database.
     *
     * This allows you to downscope the Admin SDK from its default full read and
     * write privileges. You can pass `null` to act as an unauthenticated client.
     *
     * @see https://firebase.google.com/docs/database/admin/start#authenticate-with-limited-privileges
     *
     * @param array<non-empty-string, mixed>|null $override
     */
    public function withDatabaseAuthVariableOverride(?array $override): self
    {
        $factory = clone $this;
        $factory->databaseAuthVariableOverrideMiddleware = Middleware::addDatabaseAuthVariableOverride($override);

        return $factory;
    }

    /**
     * @param array<non-empty-string, mixed> $config
     */
    public function withFirestoreClientConfig(array $config): self
    {
        $factory = clone $this;
        $factory->firestoreClientConfig = array_merge($this->firestoreClientConfig, $config);

        return $factory;
    }

    /**
     * @param non-empty-string $name
     */
    public function withDefaultStorageBucket(string $name): self
    {
        $factory = clone $this;
        $factory->defaultStorageBucket = $name;

        return $factory;
    }

    /**
     * A cache instance to use when more specific caches are not set.
     */
    public function withDefaultCache(CacheItemPoolInterface $cache): self
    {
        $factory = clone $this;
        $factory->defaultCache = $cache;

        return $factory;
    }

    public function withVerifierCache(CacheItemPoolInterface $cache): self
    {
        $factory = clone $this;
        $factory->verifierCache = $cache;

        return $factory;
    }

    public function withAuthTokenCache(CacheItemPoolInterface $cache): self
    {
        $factory = clone $this;
        $factory->authTokenCache = $cache;

        return $factory;
    }

    public function withKeySetCache(CacheItemPoolInterface $cache): self
    {
        $factory = clone $this;
        $factory->keySetCache = $cache;

        return $factory;
    }

    public function withMapperCache(mixed $cache): self
    {
        $factory = clone $this;
        $factory->mapperCache = $cache;

        return $factory;
    }

    public function withNormalizerCache(mixed $cache): self
    {
        $factory = clone $this;
        $factory->normalizerCache = $cache;

        return $factory;
    }

    public function withHttpClientOptions(HttpClientOptions $options): self
    {
        $factory = clone $this;
        $factory->httpClientOptions = $options;

        return $factory;
    }

    public function withClock(object $clock): self
    {
        if (!($clock instanceof ClockInterface)) {
            $clock = WrappingClock::wrapping($clock);
        }

        $factory = clone $this;
        $factory->clock = $clock;

        return $factory;
    }

    public function withEventDispatcher(EventDispatcherInterface $eventDispatcher): self
    {
        $factory = clone $this;
        $factory->eventDispatcher = $eventDispatcher;

        return $factory;
    }

    /**
     * @return Contract\AppCheck&Contract\AppCheckWithReplayProtection&Contract\AppCheckWithDebugTokens
     */
    public function createAppCheck(): Contract\AppCheck // @phpstan-ignore typePerfect.narrowReturnObjectType
    {
        $projectId = $this->getProjectIdWithCredentialDiscovery();
        $serviceAccount = $this->getServiceAccount();

        if (!($serviceAccount instanceof ServiceAccount)) {
            throw new RuntimeException('Unable to use AppCheck without credentials');
        }

        $http = $this->createApiClient([
            'base_uri' => 'https://firebaseappcheck.googleapis.com/v1/projects/'.$projectId.'/',
        ]);

        $keySet = new CachedKeySet(
            'https://firebaseappcheck.googleapis.com/v1/jwks',
            new Client($this->httpClientOptions->guzzleConfig()),
            $this->httpFactory,
            $this->keySetCache ?? $this->defaultCache,
            21600,
            true,
        );

        $apiClient = new AppCheck\ApiClient($http, new AppCheckApiExceptionConverter());

        return new AppCheck(
            $apiClient,
            new AppCheckTokenGenerator(
                $serviceAccount->clientEmail,
                $serviceAccount->privateKey,
                $this->clock,
            ),
            new AppCheckTokenVerifier($projectId, $keySet, $apiClient),
        );
    }

    /**
     * @phpstan-ignore typePerfect.narrowReturnObjectType
     */
    public function createAuth(): Contract\Auth
    {
        $projectId = $this->getProjectIdWithCredentialDiscovery();

        $httpClient = Util::authEmulatorHost() !== null
            ? $this->createEmulatorHttpClient()
            : $this->createApiClient();

        $credentials = $this->getGoogleAuthTokenCredentials();
        $verifierCache = $this->verifierCache ?? $this->defaultCache;
        $idTokenVerifier = IdTokenVerifier::createWithProjectIdAndCache($projectId, $verifierCache);

        if ($this->tenantId !== null) {
            $idTokenVerifier = $idTokenVerifier->withExpectedTenantId($this->tenantId);
        }

        return new Auth(
            new ApiClient(
                $projectId,
                $this->tenantId,
                $httpClient,
                new GuzzleHandler($projectId, $httpClient),
                $this->clock,
                new AuthApiExceptionConverter($this->errorResponseParser),
            ),
            $credentials instanceof SignBlobInterface
                ? new CustomTokenViaGoogleCredentials($credentials, $this->tenantId)
                : null,
            $idTokenVerifier,
            SessionCookieVerifier::createWithProjectIdAndCache($projectId, $verifierCache),
            $this->clock,
            $this->eventDispatcher,
        );
    }

    /**
     * @phpstan-ignore typePerfect.narrowReturnObjectType
     */
    public function createDatabase(): Contract\Database
    {
        $middlewares = array_filter([
            Middleware::ensureJsonSuffix(),
            $this->databaseAuthVariableOverrideMiddleware,
        ]);

        $http = Util::rtdbEmulatorHost() !== null
            ? $this->createEmulatorHttpClient($middlewares)
            : $this->createApiClient(null, $middlewares);

        $databaseUrl = $this->databaseUrl ?? sprintf('https://%s.firebaseio.com', $this->getProjectIdWithCredentialDiscovery());

        return new Database(
            GuzzleUtils::uriFor($databaseUrl),
            new Database\ApiClient(
                $http,
                UrlBuilder::create($databaseUrl),
                new DatabaseApiExceptionConverter($this->errorResponseParser),
            ),
        );
    }

    /**
     * @phpstan-ignore typePerfect.narrowReturnObjectType
     */
    public function createRemoteConfig(): Contract\RemoteConfig
    {
        $projectId = $this->getProjectIdWithCredentialDiscovery();

        $http = $this->createApiClient([
            'base_uri' => "https://firebaseremoteconfig.googleapis.com/v1/projects/{$projectId}/remoteConfig",
        ]);

        return new RemoteConfig(
            new RemoteConfig\ApiClient(
                $projectId,
                $http,
                new RemoteConfigApiExceptionConverter(),
            ),
            $this->eventDispatcher,
        );
    }

    /**
     * @phpstan-ignore typePerfect.narrowReturnObjectType
     */
    public function createMessaging(): Contract\Messaging
    {
        $projectId = $this->getProjectIdWithCredentialDiscovery();

        $errorHandler = new MessagingApiExceptionConverter($this->clock);
        $requestFactory = new RequestFactory(
            requestFactory: $this->httpFactory,
            streamFactory: $this->httpFactory,
        );

        $messagingApiClient = new Messaging\ApiClient(
            $this->createApiClient(),
            $projectId,
            $requestFactory,
        );

        $appInstanceApiClient = new AppInstanceApiClient(
            $this->createApiClient([
                'base_uri' => 'https://iid.googleapis.com',
                'headers' => [
                    'access_token_auth' => 'true',
                ],
            ]),
            $errorHandler,
        );

        return new Messaging($messagingApiClient, $appInstanceApiClient, $errorHandler, $this->eventDispatcher);
    }

    /**
     * @param non-empty-string|null $databaseName
     */
    public function createFirestore(?string $databaseName = null): Contract\Firestore
    {
        if (Util::firestoreEmulatorHost() !== null) {
            $config = [
                'projectId' => $this->getProjectIdWithoutCredentialDiscovery(),
            ];
        } else {
            $config = $this->googleCloudClientConfig();
        }

        $config += $this->firestoreClientConfig;

        if ($databaseName !== null) {
            $config['database'] = $databaseName;
        }

        return Firestore::fromConfig($config);
    }

    /**
     * @phpstan-ignore typePerfect.narrowReturnObjectType
     */
    public function createStorage(): Contract\Storage
    {
        try {
            $storageClient = new StorageClient($this->googleCloudClientConfig());
        } catch (Throwable $e) {
            throw new RuntimeException(
                message: 'Unable to create a StorageClient: '.$e->getMessage(),
                previous: $e
            );
        }

        $defaultBucket = $this->defaultStorageBucket ?? sprintf('%s.appspot.com', $this->getProjectIdWithCredentialDiscovery());

        return new Storage($storageClient, $defaultBucket);
    }

    /**
     * @param array<non-empty-string, mixed>|null $config
     * @param array<callable(callable): callable>|null $middlewares
     */
    public function createApiClient(?array $config = null, ?array $middlewares = null): Client
    {
        $credentials = $this->getGoogleAuthTokenCredentials();

        if (!($credentials instanceof FetchAuthTokenInterface)) {
            throw new RuntimeException('Unable to create an API client without credentials');
        }

        $cachePrefix = 'kreait_firebase_'.$this->getProjectIdWithCredentialDiscovery();
        $credentials = new FetchAuthTokenCache($credentials, ['prefix' => $cachePrefix], $this->authTokenCache ?? $this->defaultCache);

        try {
            $authTokenHandler = HttpHandlerFactory::build(new Client([...$this->httpClientOptions->guzzleConfig(), ...($config ?? [])]));
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to create Auth Token HTTP handler: '.$e->getMessage(), previous: $e);
        }

        $middlewares ??= [];
        $middlewares[] = new AuthTokenMiddleware($credentials, $authTokenHandler);
        $config ??= [];
        $config['auth'] = 'google_auth';

        return $this->createHttpClient($config, $middlewares);
    }

    /**
     * @param array<callable(callable): callable> $middlewares
     */
    private function createEmulatorHttpClient(array $middlewares = []): Client
    {
        $middlewares[] = GuzzleMiddleware::mapRequest(static fn(RequestInterface $request): RequestInterface => $request->withHeader('Authorization', 'Bearer owner'));

        return $this->createHttpClient(middlewares: $middlewares);
    }

    /**
     * @param array<non-empty-string, mixed>|null $config
     * @param array<callable(callable): callable>|null $middlewares
     */
    private function createHttpClient(?array $config = null, ?array $middlewares = null): Client
    {
        $config ??= [];
        $middlewares ??= [];

        $config = [...$this->httpClientOptions->guzzleConfig(), ...$config];

        $handler = HandlerStack::create($config['handler'] ?? null);

        foreach ($this->httpClientOptions->guzzleMiddlewares() as $middleware) {
            $handler->push($middleware['middleware'], $middleware['name']);
        }

        foreach ($middlewares as $middleware) {
            $handler->push($middleware);
        }

        $config['handler'] = $handler;

        return new Client($config);
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    private function googleCloudClientConfig(): array
    {
        $config = [
            'projectId' => $this->getProjectIdWithCredentialDiscovery(),
            'authCache' => $this->authTokenCache ?? $this->defaultCache,
        ];

        $credentials = $this->getGoogleAuthTokenCredentials();
        if ($credentials instanceof FetchAuthTokenInterface) {
            // google/cloud-firestore 1.x and google/cloud-storage use `credentialsFetcher`.
            // google/cloud-firestore 2.x/gax use `credentials`.
            $config['credentials'] = $credentials;
            $config['credentialsFetcher'] = $credentials;
        }

        return $config;
    }

    /**
     * @return non-empty-string
     */
    private function getProjectIdWithCredentialDiscovery(): string
    {
        $projectId = $this->projectId ?? $this->discoveredProjectId;
        if ($projectId !== null) {
            return $projectId;
        }

        $credentials = $this->getGoogleAuthTokenCredentials();
        $projectId = $credentials instanceof ProjectIdProviderInterface
            ? $credentials->getProjectId()
            : Util::getenv('GOOGLE_CLOUD_PROJECT');

        $projectId ??= $this->getServiceAccount()?->projectId;

        return $this->discoveredProjectId = $this->resolveProjectId($projectId);
    }

    /**
     * @return non-empty-string
     */
    private function getProjectIdWithoutCredentialDiscovery(): string
    {
        $projectId = $this->projectId ?? $this->discoveredProjectId;
        if ($projectId !== null) {
            return $projectId;
        }

        return $this->discoveredProjectId = $this->resolveProjectId(
            $this->serviceAccount->projectId ?? Util::getenv('GOOGLE_CLOUD_PROJECT'),
        );
    }

    /**
     * @return non-empty-string
     */
    private function resolveProjectId(?string $projectId): string
    {
        if ($projectId !== null && $projectId !== '') {
            if (preg_match('/^[a-z0-9-]{1,128}$/', $projectId) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid project ID: "%s"', $projectId));
            }

            return $projectId;
        }

        throw new RuntimeException('Unable to determine the Firebase Project ID');
    }

    private function getServiceAccount(): ?ServiceAccount
    {
        if ($this->serviceAccount instanceof ServiceAccount) {
            return $this->serviceAccount;
        }

        $googleApplicationCredentials = Util::getenv('GOOGLE_APPLICATION_CREDENTIALS');

        if ($googleApplicationCredentials !== null) {
            return $this->serviceAccount = $this->mapServiceAccount($googleApplicationCredentials);
        }

        return null;
    }

    private function getGoogleAuthTokenCredentials(): ?FetchAuthTokenInterface
    {
        if ($this->googleAuthTokenCredentials instanceof FetchAuthTokenInterface) {
            return $this->googleAuthTokenCredentials;
        }

        $serviceAccount = $this->getServiceAccount();

        if ($serviceAccount instanceof ServiceAccount) {
            $builder = new NormalizerBuilder();

            if ($this->normalizerCache !== null) {
                $builder = $builder->withCache($this->normalizerCache);
            }

            try {
                $normalized = $builder->normalizer(Format::array())->normalize($serviceAccount);
            } catch (Throwable $e) {
                throw new RuntimeException($e->getMessage(), (int) $e->getCode());
            }

            assert(is_array($normalized));

            return $this->googleAuthTokenCredentials = new ServiceAccountCredentials(
                self::API_CLIENT_SCOPES,
                $normalized,
            );
        }

        try {
            return $this->googleAuthTokenCredentials = ApplicationDefaultCredentials::getCredentials(self::API_CLIENT_SCOPES);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param string|array<mixed> $value
     */
    private function mapServiceAccount(#[SensitiveParameter] string|array $value): ServiceAccount
    {
        $input = [];
        foreach (Source::parse($value) as $key => $item) {
            $input[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = $item;
        }

        $builder = (new MapperBuilder())
            ->allowSuperfluousKeys();

        if ($this->mapperCache !== null) {
            $builder = $builder->withCache($this->mapperCache);
        }

        try {
            return $builder->mapper()->map(ServiceAccount::class, $input);
        } catch (MappingError $e) {
            $errorMessages = [];
            foreach ($e->messages() as $message) {
                $path = $message->path();
                $detail = $path === 'privateKey' ? 'Invalid value' : $message->toString();
                $errorMessages[] = '- `'.$path.'`: '.$detail;
            }

            $message = 'Could not map type `'.ServiceAccount::class.'`:'.PHP_EOL;
            $message .= implode(PHP_EOL, $errorMessages);

            throw new InvalidArgumentException($message);
        } catch (Throwable $e) {
            throw new RuntimeException($e->getMessage(), (int) $e->getCode());
        }
    }
}

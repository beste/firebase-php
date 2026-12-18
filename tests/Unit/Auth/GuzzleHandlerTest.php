<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Auth;

use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Auth\SignIn;
use Kreait\Firebase\Auth\SignIn\FailedToSignIn;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Auth\SignInAnonymously;
use Kreait\Firebase\Auth\SignInWithCustomToken;
use Kreait\Firebase\Auth\SignInWithEmailAndOobCode;
use Kreait\Firebase\Auth\SignInWithEmailAndPassword;
use Kreait\Firebase\Auth\SignInWithIdpCredentials;
use Kreait\Firebase\Auth\SignInWithRefreshToken;
use Kreait\Firebase\Util;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SensitiveParameterValue;
use Throwable;

use function ini_get;
use function ini_set;
use function is_array;
use function is_string;
use function parse_str;

use const JSON_FORCE_OBJECT;

/**
 * @internal
 */
final class GuzzleHandlerTest extends TestCase
{
    private MockHandler $httpResponses;

    /** @var list<RequestInterface> */
    private array $requests = [];

    private SignIn $action;

    private GuzzleHandler $handler;

    protected function setUp(): void
    {
        Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');

        $this->httpResponses = new MockHandler();
        $this->requests = [];
        $this->action = SignInAnonymously::new();

        $stack = HandlerStack::create($this->httpResponses);
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $this->requests[] = $request;

            return $request;
        }));

        $this->handler = new GuzzleHandler('my-project', new Client(['handler' => $stack]));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItFailsOnAnUnsupportedAction(): void
    {
        $this->expectException(FailedToSignIn::class);
        $this->handler->handle($this->createStub(SignIn::class));
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItFailsWhenGuzzleFails(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('send')->willThrowException($this->createStub(ConnectException::class));

        $handler = new GuzzleHandler('my-project', $client);

        $this->expectException(FailedToSignIn::class);
        $handler->handle($this->action);
    }

    public function testItFailsOnAnUnsuccessfulResponse(): void
    {
        $this->httpResponses->append($response = new Response(400, [], '""'));

        try {
            $this->handler->handle($this->action);
        } catch (FailedToSignIn $e) {
            $this->assertSame($response, $e->response());
            $this->assertSame($this->action, $e->action());
        }
    }

    public function testItFailsOnASuccessfulResponseWithInvalidJson(): void
    {
        $this->httpResponses->append(new Response(200, [], '{'));

        $this->expectException(FailedToSignIn::class);
        $this->handler->handle($this->action);
    }

    public function testItFailsOnNonObjectOrInvalidTokenTypesInSuccessResponse(): void
    {
        $this->httpResponses->append(
            new Response(200, [], 'null'),
            new Response(200, [], '[]'),
            new Response(200, [], '{"idToken":false}'),
            new Response(200, [], '{"idToken":""}'),
            new Response(200, [], '{"idToken":null}'),
            new Response(200, [], '{"expiresIn":[1]}'),
            new Response(200, [], '{"expiresIn":-1}'),
        );

        foreach ([0, 1, 2, 3, 4, 5, 6] as $attempt) {
            try {
                $this->handler->handle($this->action);
                $this->fail('Expected FailedToSignIn on attempt '.$attempt);
            } catch (FailedToSignIn) {
                // Expected
            }
        }

        $this->assertCount(0, $this->httpResponses);
    }

    public function testValidationFailureRedactsTokensInExceptionTraces(): void
    {
        $sentinel = 'secret-refresh-token-sentinel';
        $this->httpResponses->append(new Response(200, [], Json::encode([
            'idToken' => '',
            'refreshToken' => $sentinel,
        ])));

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $this->handler->handle($this->action);
            $this->fail('Expected FailedToSignIn.');
        } catch (FailedToSignIn $e) {
            $sawRedactedArg = false;

            for ($current = $e; $current instanceof Throwable; $current = $current->getPrevious()) {
                $this->assertStringNotContainsString($sentinel, $current->getMessage());
                $this->assertTraceDoesNotContainSecret($current->getTrace(), $sentinel, $sawRedactedArg);
            }

            $this->assertTrue($sawRedactedArg);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    /**
     * @param array<mixed> $trace
     */
    private function assertTraceDoesNotContainSecret(array $trace, string $secret, bool &$sawRedactedArg): void
    {
        foreach ($trace as $value) {
            if ($value instanceof SensitiveParameterValue) {
                $sawRedactedArg = true;

                continue;
            }

            if (is_string($value)) {
                $this->assertStringNotContainsString($secret, $value);

                continue;
            }

            if (is_array($value)) {
                $this->assertTraceDoesNotContainSecret($value, $secret, $sawRedactedArg);
            }
        }
    }

    public function testItWorks(): void
    {
        $this->httpResponses->append(new Response(200, [], Json::encode([
            'id_token' => 'id_token',
            'refresh_token' => 'refresh_token',
            'access_token' => 'access_token',
            'expires_in' => 3600,
        ], JSON_FORCE_OBJECT)));

        $result = $this->handler->handle($this->action);

        $this->assertSame('id_token', $result->idToken());
        $this->assertSame('refresh_token', $result->refreshToken());
        $this->assertSame('access_token', $result->accessToken());
        $this->assertSame(3600, $result->ttl());
    }

    public function testSignInActionsAreImmutable(): void
    {
        $anonymous = SignInAnonymously::new();
        $this->assertNotSame($anonymous, $anonymous->withTenantId('tenant-1'));

        $customToken = SignInWithCustomToken::fromValue('custom-token');
        $this->assertNotSame($customToken, $customToken->withTenantId('tenant-1'));

        $emailPassword = SignInWithEmailAndPassword::fromValues('user@example.com', 'secret');
        $this->assertNotSame($emailPassword, $emailPassword->withTenantId('tenant-1'));

        $emailOob = SignInWithEmailAndOobCode::fromValues('user@example.com', 'oob-code');
        $this->assertNotSame($emailOob, $emailOob->withTenantId('tenant-1'));

        $idp = SignInWithIdpCredentials::withAccessTokenAndOauthTokenSecret('google.com', 'at', 'sec');
        $withLink = $idp->withLinkingIdToken('link');
        $withNonce = $withLink->withRawNonce('nonce');
        $withUri = $withNonce->withRequestUri('http://localhost');
        $withTenant = $withUri->withTenantId('tenant-1');
        $this->assertNotSame($idp, $withLink);
        $this->assertNotSame($withLink, $withNonce);
        $this->assertNotSame($withNonce, $withUri);
        $this->assertNotSame($withUri, $withTenant);

        $refresh = SignInWithRefreshToken::fromValue('refresh-token');
        $this->assertNotSame($refresh, $refresh->withTenantId('tenant-1'));
    }

    public function testItHandlesAllSignInActions(): void
    {
        $actions = [
            SignInAnonymously::new()->withTenantId('tenant-1'),
            SignInWithCustomToken::fromValue('custom-token')->withTenantId('tenant-1'),
            SignInWithEmailAndPassword::fromValues('user@example.com', 'secret')->withTenantId('tenant-1'),
            SignInWithEmailAndOobCode::fromValues('user@example.com', 'oob-code')->withTenantId('tenant-1'),
            SignInWithIdpCredentials::withAccessTokenAndOauthTokenSecret('google.com', 'at', 'sec')
                ->withLinkingIdToken('link')
                ->withRawNonce('nonce')
                ->withRequestUri('http://localhost')
                ->withTenantId('tenant-1'),
            SignInWithIdpCredentials::withIdToken('google.com', 'idt'),
            SignInWithRefreshToken::fromValue('refresh-token')->withTenantId('tenant-1'),
        ];

        foreach ($actions as $action) {
            $this->httpResponses->append(new Response(200, [], '{"idToken":"id","refreshToken":"ref","localId":"uid"}'));
            $result = $this->handler->handle($action);
            $this->assertSame('id', $result->idToken());
        }

        $this->assertCount(7, $this->requests);

        $this->assertStringEndsWith('/accounts:signUp', (string) $this->requests[0]->getUri());
        $this->assertSame('application/json; charset=UTF-8', $this->requests[0]->getHeaderLine('Content-Type'));
        // SignInAnonymously does not implement IsTenantAware, so tenantId is omitted from the request body
        $this->assertSame(
            ['returnSecureToken' => true, 'targetProjectId' => 'my-project'],
            Json::decode((string) $this->requests[0]->getBody(), true),
        );

        $this->assertStringEndsWith('/accounts:signInWithCustomToken', (string) $this->requests[1]->getUri());
        $this->assertSame(
            ['returnSecureToken' => true, 'targetProjectId' => 'my-project', 'tenantId' => 'tenant-1', 'token' => 'custom-token'],
            Json::decode((string) $this->requests[1]->getBody(), true),
        );

        $this->assertStringEndsWith('/accounts:signInWithPassword', (string) $this->requests[2]->getUri());
        $this->assertSame(
            [
                'returnSecureToken' => true,
                'targetProjectId' => 'my-project',
                'tenantId' => 'tenant-1',
                'email' => 'user@example.com',
                'password' => 'secret',
            ],
            Json::decode((string) $this->requests[2]->getBody(), true),
        );

        $this->assertStringEndsWith('/accounts:signInWithEmailLink', (string) $this->requests[3]->getUri());
        $this->assertSame(
            [
                'returnSecureToken' => true,
                'targetProjectId' => 'my-project',
                'tenantId' => 'tenant-1',
                'email' => 'user@example.com',
                'oobCode' => 'oob-code',
            ],
            Json::decode((string) $this->requests[3]->getBody(), true),
        );

        $this->assertStringEndsWith('/accounts:signInWithIdp', (string) $this->requests[4]->getUri());
        $idpBody = Json::decode((string) $this->requests[4]->getBody(), true);
        $this->assertTrue($idpBody['returnSecureToken']);
        $this->assertTrue($idpBody['returnIdpCredential']);
        $this->assertSame('my-project', $idpBody['targetProjectId']);
        $this->assertSame('tenant-1', $idpBody['tenantId']);
        $this->assertSame('http://localhost', $idpBody['requestUri']);
        $this->assertSame('link', $idpBody['idToken']);
        parse_str((string) $idpBody['postBody'], $idpPostBody);
        $this->assertSame(
            ['access_token' => 'at', 'providerId' => 'google.com', 'oauth_token_secret' => 'sec', 'nonce' => 'nonce'],
            $idpPostBody,
        );

        $idpIdTokenBody = Json::decode((string) $this->requests[5]->getBody(), true);
        $this->assertArrayNotHasKey('tenantId', $idpIdTokenBody);
        $this->assertArrayNotHasKey('idToken', $idpIdTokenBody);
        parse_str((string) $idpIdTokenBody['postBody'], $idpIdTokenPostBody);
        $this->assertSame(['id_token' => 'idt', 'providerId' => 'google.com'], $idpIdTokenPostBody);

        $this->assertSame('https://securetoken.googleapis.com/v1/token', (string) $this->requests[6]->getUri());
        $this->assertSame('application/x-www-form-urlencoded', $this->requests[6]->getHeaderLine('Content-Type'));
        $this->assertSame('application/json', $this->requests[6]->getHeaderLine('Accept'));
        parse_str((string) $this->requests[6]->getBody(), $refreshBody);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'refresh-token'], $refreshBody);
    }
}

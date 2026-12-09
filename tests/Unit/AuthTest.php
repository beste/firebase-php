<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Clock\FrozenClock;
use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Auth;
use Kreait\Firebase\Auth\ApiClient;
use Kreait\Firebase\Auth\CreateActionLink\FailedToCreateActionLink;
use Kreait\Firebase\Auth\Event\CustomUserClaimsChanged;
use Kreait\Firebase\Auth\Event\EmailActionLinkSent;
use Kreait\Firebase\Auth\Event\RefreshTokensRevoked;
use Kreait\Firebase\Auth\Event\UserCreated;
use Kreait\Firebase\Auth\Event\UserDeleted;
use Kreait\Firebase\Auth\Event\UsersDeleted;
use Kreait\Firebase\Auth\Event\UserUpdated;
use Kreait\Firebase\Auth\SendActionLink\FailedToSendActionLink;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\JWT\IdTokenVerifier;
use Kreait\Firebase\JWT\SessionCookieVerifier;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;

use function iterator_to_array;
use function parse_str;

/**
 * @internal
 */
final class AuthTest extends TestCase
{
    public function testItDispatchesEventsAfterAuthChanges(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            /** @var list<object> */
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;

                return $event;
            }
        };

        $client = new Client(['handler' => new MockHandler([
            new Response(200, [], '{"localId":"created"}'),
            new Response(200, [], '{"users":[{"localId":"created","createdAt":"0"}]}'),
            new Response(200, [], '{"localId":"updated"}'),
            new Response(200, [], '{"users":[{"localId":"updated","createdAt":"0"}]}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{}'),
            new Response(200, [], '{"localId":"unlinked"}'),
            new Response(200, [], '{"users":[{"localId":"unlinked","createdAt":"0"}]}'),
            new Response(200, [], '{}'),
        ])]);
        $clock = FrozenClock::fromUTC();

        $auth = new Auth(
            new ApiClient(
                'project-id',
                null,
                $client,
                new GuzzleHandler('project-id', $client),
                $clock,
                new AuthApiExceptionConverter(new ErrorResponseParser()),
            ),
            null,
            IdTokenVerifier::createWithProjectId('project-id'),
            SessionCookieVerifier::createWithProjectId('project-id'),
            $clock,
            $dispatcher,
        );

        $created = $auth->createUser([]);
        $updated = $auth->updateUser('updated', []);
        $auth->deleteUser('deleted');
        $deleted = $auth->deleteUsers(['first', 'second']);
        $auth->setCustomUserClaims('claimed', ['admin' => true]);
        $auth->revokeRefreshTokens('revoked');
        $unlinked = $auth->unlinkProvider('unlinked', 'google.com');
        $auth->sendPasswordResetLink('user@example.com', null, 'de');

        $this->assertEquals([
            new UserCreated($created),
            new UserUpdated($updated),
            new UserDeleted('deleted'),
            new UsersDeleted(['first', 'second'], $deleted),
            new CustomUserClaimsChanged('claimed', ['admin' => true]),
            new RefreshTokensRevoked('revoked'),
            new UserUpdated($unlinked),
            new EmailActionLinkSent('PASSWORD_RESET', 'user@example.com', 'de'),
        ], $dispatcher->events);
    }

    public function testTenantActionLinksAndNotFoundLookups(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $auth = $this->createRecordingAuth('tenant-1', [
            // sendSignInWithEmailLink
            new Response(200, [], '{}'),
            // sendEmailActionLink unsupported -> FailedToSendActionLink
            new Response(400, [], '{"error":{"message":"INVALID_REQ_TYPE"}}'),
            // getEmailActionLink unsupported -> FailedToCreateActionLink
            new Response(400, [], '{"error":{"message":"INVALID_REQ_TYPE"}}'),
            // sendEmailVerificationLink -> user lookup empty -> FailedToSendActionLink
            new Response(200, [], '{}'),
            // sendEmailVerificationLink -> user found, signInAsUser fails (no tokenGenerator) -> FailedToSendActionLink
            new Response(200, [], '{"users":[{"localId":"u1","email":"disabled@example.com","createdAt":"0"}]}'),
            // changeUserPassword
            new Response(200, [], '{"localId":"u1"}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"}]}'),
            // getUserByEmail / getUserByPhoneNumber not found
            new Response(200, [], '{}'),
            new Response(200, [], '{}'),
        ], $requests);

        $auth->sendSignInWithEmailLink('user@example.com');
        $sendBody = Json::decode((string) $requests[0]->getBody(), true);
        $this->assertSame('tenant-1', $sendBody['tenantId']);
        $this->assertStringContainsString('/tenants/tenant-1/', (string) $requests[0]->getUri());

        try {
            $auth->sendEmailActionLink('unsupported', 'user@example.com');
            $this->fail('Expected FailedToSendActionLink.');
        } catch (FailedToSendActionLink $e) {
            $this->assertStringContainsString('INVALID_REQ_TYPE', $e->getMessage());
        }

        try {
            $auth->getEmailActionLink('unsupported', 'user@example.com');
            $this->fail('Expected FailedToCreateActionLink.');
        } catch (FailedToCreateActionLink $e) {
            $this->assertStringContainsString('INVALID_REQ_TYPE', $e->getMessage());
        }

        try {
            $auth->sendEmailVerificationLink('missing@example.com');
            $this->fail('Expected FailedToSendActionLink.');
        } catch (FailedToSendActionLink $e) {
            $this->assertStringContainsString('missing@example.com', $e->getMessage());
        }

        try {
            $auth->sendEmailVerificationLink('disabled@example.com');
            $this->fail('Expected FailedToSendActionLink when signInAsUser fails.');
        } catch (FailedToSendActionLink $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame('u1', $auth->changeUserPassword('u1', 'new-secret')->uid);

        try {
            $auth->getUserByEmail('missing@example.com');
            $this->fail('Expected UserNotFound for email.');
        } catch (UserNotFound $e) {
            $this->assertStringContainsString('missing@example.com', $e->getMessage());
        }

        try {
            $auth->getUserByPhoneNumber('+1234567890');
            $this->fail('Expected UserNotFound for phone.');
        } catch (UserNotFound $e) {
            $this->assertStringContainsString('+1234567890', $e->getMessage());
        }
    }

    public function testListUsersClampsBatchSizeAndIdpSignInSendsParameters(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $auth = $this->createRecordingAuth('tenant-1', [
            // listUsers(2, 99) -> must clamp batch size to 2 and stop yielding at maxResults
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"},{"localId":"u2","createdAt":"0"},{"localId":"u3","createdAt":"0"}]}'),
            // signInWithIdpAccessToken (with and without oauthTokenSecret)
            new Response(200, [], '{"idToken":"id1","localId":"u1"}'),
            new Response(200, [], '{"idToken":"id1b","localId":"u1"}'),
            // signInWithIdpIdToken
            new Response(200, [], '{"idToken":"id2","localId":"u2"}'),
        ], $requests);

        $this->assertCount(2, iterator_to_array($auth->listUsers(2, 99)));
        parse_str($requests[0]->getUri()->getQuery(), $listQuery);
        $this->assertSame('2', $listQuery['maxResults'] ?? null);

        $this->assertSame('id1', $auth->signInWithIdpAccessToken('google.com', 'at', 'http://cb', 'secret', 'link', 'nonce')->idToken());
        $accessBody = Json::decode((string) $requests[1]->getBody(), true);
        $this->assertSame('tenant-1', $accessBody['tenantId']);
        $this->assertSame('http://cb', $accessBody['requestUri']);
        $this->assertSame('link', $accessBody['idToken']);
        parse_str((string) $accessBody['postBody'], $accessPostBody);
        $this->assertSame([
            'access_token' => 'at',
            'providerId' => 'google.com',
            'oauth_token_secret' => 'secret',
            'nonce' => 'nonce',
        ], $accessPostBody);

        $this->assertSame('id1b', $auth->signInWithIdpAccessToken('google.com', 'at')->idToken());
        $minimalBody = Json::decode((string) $requests[2]->getBody(), true);
        parse_str((string) $minimalBody['postBody'], $minimalPostBody);
        $this->assertSame(['access_token' => 'at', 'providerId' => 'google.com'], $minimalPostBody);

        $this->assertSame('id2', $auth->signInWithIdpIdToken('google.com', 'idt', 'http://cb', 'link', 'nonce')->idToken());
        $idTokenBody = Json::decode((string) $requests[3]->getBody(), true);
        $this->assertSame('link', $idTokenBody['idToken']);
        parse_str((string) $idTokenBody['postBody'], $idTokenPostBody);
        $this->assertSame([
            'id_token' => 'idt',
            'providerId' => 'google.com',
            'nonce' => 'nonce',
        ], $idTokenPostBody);
    }

    /**
     * @param non-empty-string|null $tenantId
     * @param list<Response> $responses
     * @param list<RequestInterface> $requests
     */
    private function createRecordingAuth(?string $tenantId, array $responses, array &$requests): Auth
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));

        $client = new Client(['handler' => $stack]);
        $clock = FrozenClock::fromUTC();

        return new Auth(
            new ApiClient(
                'project-id',
                $tenantId,
                $client,
                new GuzzleHandler('project-id', $client),
                $clock,
                new AuthApiExceptionConverter(new ErrorResponseParser()),
            ),
            null,
            IdTokenVerifier::createWithProjectId('project-id'),
            SessionCookieVerifier::createWithProjectId('project-id'),
            $clock,
        );
    }
}

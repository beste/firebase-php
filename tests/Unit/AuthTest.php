<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Beste\Clock\FrozenClock;
use Beste\Json;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Kreait\Firebase\Auth;
use Kreait\Firebase\Auth\ActionCodeSettings\ValidatedActionCodeSettings;
use Kreait\Firebase\Auth\ApiClient;
use Kreait\Firebase\Auth\CreateActionLink\FailedToCreateActionLink;
use Kreait\Firebase\Auth\CreateSessionCookie\FailedToCreateSessionCookie;
use Kreait\Firebase\Auth\DeleteUsersResult;
use Kreait\Firebase\Auth\Event\CustomUserClaimsChanged;
use Kreait\Firebase\Auth\Event\EmailActionLinkSent;
use Kreait\Firebase\Auth\Event\RefreshTokensRevoked;
use Kreait\Firebase\Auth\Event\UserCreated;
use Kreait\Firebase\Auth\Event\UserDeleted;
use Kreait\Firebase\Auth\Event\UsersDeleted;
use Kreait\Firebase\Auth\Event\UserUpdated;
use Kreait\Firebase\Auth\MfaInfo;
use Kreait\Firebase\Auth\SendActionLink\FailedToSendActionLink;
use Kreait\Firebase\Auth\SignIn\FailedToSignIn;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Auth\UserQuery;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Exception\Auth\AuthError;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\JWT\IdTokenVerifier;
use Kreait\Firebase\JWT\SessionCookieVerifier;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestInterface;
use Throwable;
use UnexpectedValueException;

use function array_keys;
use function count;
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

    public function testUserQuerySendsTheFilterToTheSelectedTenant(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth('tenant-1', [
            new Response(200, [], '{"userInfo":[{"localId":"u1","createdAt":0},{"localId":"u2","createdAt":"0"}]}'),
        ], $requests);

        $query = UserQuery::all()->withFilter(UserQuery::FILTER_EMAIL, 'user@example.com')->withOffset(0);
        $users = $auth->queryUsers($query);

        $this->assertSame(['u1', 'u2'], array_keys($users));
        $this->assertSame('u1', $users['u1']->uid);
        $this->assertFalse($users['u1']->emailVerified);
        $this->assertFalse($users['u1']->disabled);
        $this->assertStringEndsWith('/projects/project-id/tenants/tenant-1/accounts:query', $requests[0]->getUri()->getPath());
        $body = Json::decode((string) $requests[0]->getBody(), true);
        $this->assertTrue($body['returnUserInfo']);
        $this->assertSame(0, $body['offset']);
        $this->assertSame(['email' => 'user@example.com'], $body['expression']);
    }

    #[TestWith(['{}'])]
    #[TestWith(['{"email":""}'])]
    public function testPasswordResetCodeRequiresANonEmptyEmail(string $body): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [new Response(200, [], $body)], $requests);

        $this->expectException(AuthError::class);
        $auth->verifyPasswordResetCode('code');
    }

    public function testMissingPasswordResetLinkIsAnErrorEvenOnHttpSuccess(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [new Response(200, [], '{}')], $requests);

        $this->expectException(FailedToCreateActionLink::class);
        $auth->getPasswordResetLink('user@example.com');
    }

    #[TestWith([200, 'Unable to parse the response data'])]
    #[TestWith([502, 'Failed to create action link'])]
    public function testMalformedJsonWhenCreatingAnActionLink(int $status, string $message): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [new Response($status, [], '<html>Bad Gateway</html>')], $requests);

        $this->expectException(FailedToCreateActionLink::class);
        $this->expectExceptionMessage($message);
        $auth->getPasswordResetLink('user@example.com');
    }

    #[TestWith([200, 'Unable to parse the response data'])]
    #[TestWith([502, 'Failed to create session cookie'])]
    public function testMalformedJsonWhenCreatingASessionCookie(int $status, string $message): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [new Response($status, [], '<html>Bad Gateway</html>')], $requests);

        $this->expectException(FailedToCreateSessionCookie::class);
        $this->expectExceptionMessage($message);
        $auth->createSessionCookie('id-token', 3600);
    }

    public function testCreatingAndSendingActionLinksPreserveTheConnectionError(): void
    {
        $requests = [];
        $failure = new ConnectException('offline', new Request('POST', '/accounts:sendOobCode'));
        $auth = $this->createRecordingAuth(null, [$failure, $failure], $requests);

        try {
            $auth->getPasswordResetLink('user@example.com');
            $this->fail('Expected FailedToCreateActionLink.');
        } catch (FailedToCreateActionLink $e) {
            $this->assertSame($failure, $e->getPrevious());
        }

        try {
            $auth->sendPasswordResetLink('user@example.com');
            $this->fail('Expected FailedToSendActionLink.');
        } catch (FailedToSendActionLink $e) {
            $this->assertSame($failure, $e->getPrevious());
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

    public function testApiRequestsSendExpectedUrlsHeadersAndPayloads(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            // createUser + getUser
            new Response(200, [], '{"localId":"u1"}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"}]}'),
            // getUsers
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"},{"localId":"u2","createdAt":"0"}]}'),
            // getUserByEmail
            new Response(200, [], '{"users":[{"localId":"u1","email":"a@example.com","createdAt":"0"}]}'),
            // getUserByPhoneNumber
            new Response(200, [], '{"users":[{"localId":"u1","phoneNumber":"+1234567890","createdAt":"0"}]}'),
            // listUsers default maxResults + pagination
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"}],"nextPageToken":"tok2"}'),
            new Response(200, [], '{"users":[{"localId":"u2","createdAt":"0"}]}'),
            // deleteUser
            new Response(200, [], '{}'),
            // deleteUsers (default force=false)
            new Response(200, [], '{}'),
            // revokeRefreshTokens
            new Response(200, [], '{}'),
            // unlinkProvider + getUser
            new Response(200, [], '{"localId":"u1"}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"}]}'),
            // getEmailActionLink
            new Response(200, [], '{"oobLink":"https://example.com/oob"}'),
            // sendEmailActionLink
            new Response(200, [], '{}'),
            // createSessionCookie success
            new Response(200, [], '{"sessionCookie":"cookie-val"}'),
            // createSessionCookie connection error
            new ConnectException('offline', new Request('POST', 'https://example.com')),
            // signInWithIdpAccessToken & signInWithIdpIdToken trim redirectUrl
            new Response(200, [], '{"idToken":"id1","localId":"u1"}'),
            new Response(200, [], '{"idToken":"id2","localId":"u2"}'),
        ], $requests);

        $auth->createUser(['displayName' => 'Jane']);
        $this->assertSame(['displayName' => 'Jane', 'targetProjectId' => 'project-id'], Json::decode((string) $requests[0]->getBody(), true));
        $this->assertSame(['localId' => ['u1']], Json::decode((string) $requests[1]->getBody(), true));

        $users = $auth->getUsers(['u1', 'u2']);
        $this->assertSame(['u1', 'u2'], array_keys($users));
        $this->assertSame(['localId' => ['u1', 'u2']], Json::decode((string) $requests[2]->getBody(), true));

        $auth->getUserByEmail('a@example.com');
        $this->assertSame(['email' => ['a@example.com']], Json::decode((string) $requests[3]->getBody(), true));

        $auth->getUserByPhoneNumber('+1234567890');
        $this->assertSame(['phoneNumber' => ['+1234567890']], Json::decode((string) $requests[4]->getBody(), true));

        $listed = iterator_to_array($auth->listUsers());
        $this->assertCount(2, $listed);
        parse_str($requests[5]->getUri()->getQuery(), $page1Query);
        $this->assertSame(['maxResults' => '1000'], $page1Query);
        parse_str($requests[6]->getUri()->getQuery(), $page2Query);
        $this->assertSame(['maxResults' => '1000', 'nextPageToken' => 'tok2'], $page2Query);

        $auth->deleteUser('u1');
        $this->assertSame(['localId' => 'u1'], Json::decode((string) $requests[7]->getBody(), true));

        $auth->deleteUsers(['u1', 'u2']);
        $this->assertSame(['localIds' => ['u1', 'u2'], 'force' => false], Json::decode((string) $requests[8]->getBody(), true));

        $auth->revokeRefreshTokens('u1');
        $revokeBody = Json::decode((string) $requests[9]->getBody(), true);
        $this->assertSame('u1', $revokeBody['localId'] ?? null);
        $this->assertIsString($revokeBody['validSince'] ?? null);

        $auth->unlinkProvider('u1', 'google.com');
        $this->assertSame(
            ['localId' => 'u1', 'deleteProvider' => ['google.com']],
            Json::decode((string) $requests[10]->getBody(), true),
        );

        $settings = ValidatedActionCodeSettings::fromArray(['url' => 'https://example.com/continue']);
        $link = $auth->getPasswordResetLink('a@example.com', $settings, 'fr');
        $this->assertSame('https://example.com/oob', $link);
        $this->assertSame('fr', $requests[12]->getHeaderLine('X-Firebase-Locale'));
        $this->assertSame('application/json; charset=UTF-8', $requests[12]->getHeaderLine('Content-Type'));
        $createLinkBody = Json::decode((string) $requests[12]->getBody(), true);
        $this->assertSame('PASSWORD_RESET', $createLinkBody['requestType'] ?? null);
        $this->assertTrue($createLinkBody['returnOobLink'] ?? null);
        $this->assertSame('https://example.com/continue', $createLinkBody['continueUrl']);

        $auth->sendPasswordResetLink('a@example.com', null, 'de');
        $this->assertSame('de', $requests[13]->getHeaderLine('X-Firebase-Locale'));
        $sendLinkBody = Json::decode((string) $requests[13]->getBody(), true);
        $this->assertSame('PASSWORD_RESET', $sendLinkBody['requestType'] ?? null);

        $cookie = $auth->createSessionCookie('id-token-1', 3600);
        $this->assertSame('cookie-val', $cookie);
        $this->assertSame(
            ['idToken' => 'id-token-1', 'validDuration' => 3600],
            Json::decode((string) $requests[14]->getBody(), true),
        );

        try {
            $auth->createSessionCookie('id-token-2', 3600);
            $this->fail('Expected FailedToCreateSessionCookie.');
        } catch (FailedToCreateSessionCookie $e) {
            $this->assertSame(0, $e->getCode());
        }

        $auth->signInWithIdpAccessToken('google.com', 'at', '  http://cb  ');
        $this->assertSame('http://cb', Json::decode((string) $requests[16]->getBody(), true)['requestUri'] ?? null);

        $auth->signInWithIdpIdToken('google.com', 'idt', '  http://cb  ');
        $this->assertSame('http://cb', Json::decode((string) $requests[17]->getBody(), true)['requestUri'] ?? null);

        $countBeforeInvalidUtf8 = count($requests);
        try {
            $auth->createUser(['displayName' => "\xFF"]);
            $this->fail('Expected UnexpectedValueException.');
        } catch (UnexpectedValueException) {
            $this->assertCount($countBeforeInvalidUtf8, $requests);
        }
    }

    public function testSendActionLinkAndSignInConvertNonJsonErrorResponses(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(502, [], '<html>502 Bad Gateway</html>'),
            new Response(502, [], '<html>502 Bad Gateway</html>'),
        ], $requests);

        try {
            $auth->signInWithEmailAndPassword('user@example.com', 'secret123');
            $this->fail('Expected FailedToSignIn.');
        } catch (FailedToSignIn $e) {
            $this->assertSame('Failed to sign in', $e->getMessage());
            $this->assertSame(502, $e->response()?->getStatusCode());
        }

        try {
            $auth->sendPasswordResetLink('user@example.com');
            $this->fail('Expected FailedToSendActionLink.');
        } catch (FailedToSendActionLink $e) {
            $this->assertSame('Failed to send action link', $e->getMessage());
            $this->assertSame(502, $e->response()?->getStatusCode());
        }

        $this->assertCount(2, $requests);
    }

    public function testAuthFailedExceptionsIgnoreNonStringErrorMessages(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(400, [], '{"error":{"message":[]}}'),
            new Response(400, [], '{"error":{"message":[]}}'),
            new Response(400, [], '{"error":{"message":[]}}'),
            new Response(400, [], '{"error":{"message":[]}}'),
        ], $requests);

        try {
            $auth->createSessionCookie('id-token', 3600);
            $this->fail('Expected FailedToCreateSessionCookie.');
        } catch (FailedToCreateSessionCookie $e) {
            $this->assertSame('Failed to create session cookie', $e->getMessage());
        }

        try {
            $auth->getPasswordResetLink('user@example.com');
            $this->fail('Expected FailedToCreateActionLink.');
        } catch (FailedToCreateActionLink $e) {
            $this->assertSame('Failed to create action link', $e->getMessage());
        }

        try {
            $auth->sendPasswordResetLink('user@example.com');
            $this->fail('Expected FailedToSendActionLink.');
        } catch (FailedToSendActionLink $e) {
            $this->assertSame('Failed to send action link', $e->getMessage());
        }

        try {
            $auth->signInWithEmailAndPassword('user@example.com', 'secret123');
            $this->fail('Expected FailedToSignIn.');
        } catch (FailedToSignIn $e) {
            $this->assertSame('Failed to sign in', $e->getMessage());
        }

        $this->assertCount(4, $requests);
    }

    public function testActionLinkAndSessionCookieRejectInvalidSuccessValues(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(200, [], '{"oobLink":false}'),
            new Response(200, [], '{"oobLink":true}'),
            new Response(200, [], '{"oobLink":""}'),
            new Response(200, [], 'null'),
            new Response(200, [], '{"sessionCookie":false}'),
            new Response(200, [], '{"sessionCookie":""}'),
            new Response(200, [], 'null'),
        ], $requests);

        for ($i = 0; $i < 4; ++$i) {
            try {
                $auth->getPasswordResetLink('user@example.com');
                $this->fail('Expected FailedToCreateActionLink.');
            } catch (FailedToCreateActionLink) {
                // Expected
            }
        }

        for ($i = 0; $i < 3; ++$i) {
            try {
                $auth->createSessionCookie('id-token', 3600);
                $this->fail('Expected FailedToCreateSessionCookie.');
            } catch (FailedToCreateSessionCookie) {
                // Expected
            }
        }

        $this->assertCount(7, $requests);
    }

    public function testAuthMethodsConvertMalformedSuccessResponsesAndInvalidShapes(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(200, [], '{"email":null}'),
            new Response(200, [], '<html>oops</html>'),
            new Response(200, [], '[]'),
            new Response(200, [], '{"email":null}'),
            new Response(200, [], '<html>oops</html>'),
            new Response(200, [], '{"localId":null}'),
            new Response(200, [], '<html>oops</html>'),
            new Response(200, [], '{"users":null}'),
            new Response(200, [], '{"users":{}}'),
            new Response(200, [], '{"users":{"0":{"localId":"x","createdAt":"0"}}}'),
            new Response(200, [], '{"users":null}'),
            new Response(200, [], '{"users":[null]}'),
            new Response(200, [], '{"users":[{"localId":"u1"}]}'),
            new Response(200, [], '{"users":[{"localId":"","createdAt":"0"}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","customAttributes":null}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","customAttributes":"null"}]}'),
            new Response(200, [], '<html>oops</html>'),
            new Response(200, [], '{"errors":false}'),
            new Response(200, [], '{"errors":null}'),
            new Response(200, [], '{"errors":[false,false]}'),
            new Response(200, [], '{"errors":[{"index":1,"localId":"u1","message":"bad"}]}'),
            new Response(200, [], '{"errors":[{"index":0,"localId":"u1","message":"a"},{"index":0,"localId":"u1","message":"b"}]}'),
            new Response(200, [], '{"errors":[{"index":0,"localId":"u2","message":"mismatch"}]}'),
            new Response(200, [], '{"users":[{"localId":"0","createdAt":"0"}]}'),
        ], $requests);

        $calls = [
            static fn(): string => $auth->verifyPasswordResetCode('code'),
            static fn(): string => $auth->verifyPasswordResetCode('code'),
            static fn(): string => $auth->verifyPasswordResetCode('code'),
            static fn(): string => $auth->confirmPasswordReset('code', 'secret123'),
            static fn(): UserRecord => $auth->createUser([]),
            static fn(): UserRecord => $auth->createUser([]),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUser('u1'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): UserRecord => $auth->getUserByEmail('user@example.com'),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1', 'u2']),
            static fn(): DeleteUsersResult => $auth->deleteUsers(['u1', 'u2']),
        ];

        foreach ($calls as $index => $call) {
            try {
                $call();
                $this->fail('Expected AuthError for case #'.$index);
            } catch (AuthError) {
                // Expected
            }
        }

        $zeroUser = $auth->getUserByEmail('zero@example.com');
        $this->assertSame('0', $zeroUser->uid);
        $this->assertCount(count($calls) + 1, $requests);
    }

    public function testListUsersStopsOnEmptyNextPageTokenAndRejectsInvalidToken(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(200, [], '{"users":[],"nextPageToken":""}'),
            new Response(200, [], '{"users":[],"nextPageToken":123}'),
        ], $requests);

        $this->assertSame([], iterator_to_array($auth->listUsers()));
        $this->assertCount(1, $requests);

        $this->expectException(AuthError::class);
        iterator_to_array($auth->listUsers());
    }

    public function testNumericCustomClaimsRoundTripThroughUpdateUserAndHttpErrorsOverride(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"localId":"u1"}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0","customAttributes":"{\"0\":\"x\"}"}]}'),
            new Response(400, [], '{"error":{"message":"INVALID_ARGUMENT"}}'),
        ]));
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request) use (&$requests): RequestInterface {
            $requests[] = $request;

            return $request;
        }));
        $client = new Client([
            'handler' => $stack,
            'http_errors' => false,
        ]);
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
        );

        $updated = $auth->updateUser('u1', ['customClaims' => ['0' => 'x']]);
        $this->assertSame(['0' => 'x'], $updated->customClaims);
        $this->assertSame('{"0":"x"}', Json::decode((string) $requests[0]->getBody(), true)['customAttributes'] ?? null);

        $this->expectException(AuthError::class);
        $auth->deleteUsers(['u1', 'u2']);
    }

    public function testUserRecordRejectsMalformedMfaInfoAndParsesValidMfaLists(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":{"mfaEnrollmentId":"mfa-1"}}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":{}}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":{"0":{"mfaEnrollmentId":"first"}}}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":false}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":[null]}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":[[]]}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000"},{"localId":"u2","createdAt":"1700000000000","mfaInfo":{}}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":""}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"not-a-date"}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":[]}]}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"1700000000000","mfaInfo":[{"mfaEnrollmentId":"mfa-1","phoneInfo":"+15551234567"}]}]}'),
        ], $requests);

        foreach ([0, 1, 2, 3, 4, 5, 6] as $attempt) {
            try {
                $auth->getUser('u1');
                $this->fail('Expected AuthError for malformed mfaInfo case #'.$attempt);
            } catch (AuthError) {
                // Expected
            }
        }

        try {
            $auth->getUser('u1');
            $this->fail('Expected AuthError for empty createdAt.');
        } catch (AuthError $e) {
            $this->assertNull($e->getPrevious());
        }

        try {
            $auth->getUser('u1');
            $this->fail('Expected AuthError for unparseable createdAt.');
        } catch (AuthError $e) {
            $this->assertInstanceOf(Throwable::class, $e->getPrevious());
        }

        $this->assertNull($auth->getUser('u1')->mfaInfo);

        $enrolled = $auth->getUser('u1');
        $this->assertInstanceOf(MfaInfo::class, $enrolled->mfaInfo);
        $this->assertSame('mfa-1', $enrolled->mfaInfo->mfaEnrollmentId);
        $this->assertSame('+15551234567', $enrolled->mfaInfo->phoneInfo);

        // Also cover direct UserRecord::fromResponseData() validation for non-list / non-array shapes
        foreach ([
            ['localId' => 'u1', 'createdAt' => '1700000000000', 'mfaInfo' => ['mfaEnrollmentId' => 'mfa-1']],
            ['localId' => 'u1', 'createdAt' => '1700000000000', 'mfaInfo' => false],
            ['localId' => 'u1', 'createdAt' => '1700000000000', 'mfaInfo' => [null]],
        ] as $index => $payload) {
            try {
                UserRecord::fromResponseData($payload);
                $this->fail('Expected AuthError for direct UserRecord::fromResponseData case #'.$index);
            } catch (AuthError) {
                // Expected
            }
        }
    }

    public function testDeleteUsersCountsAndConfirmPasswordResetDefaultRevocation(): void
    {
        $requests = [];
        $auth = $this->createRecordingAuth(null, [
            new Response(200, [], '{"errors":[{"index":0,"localId":"u1","message":"NOT_FOUND"}]}'),
            new Response(200, [], '{"errors":[{"index":0,"localId":"u1","message":"ERR_0"},{"index":1,"localId":"u2","message":"ERR_1"}]}'),
            new Response(200, [], '{"email":"user@example.com"}'),
            new Response(200, [], '{"users":[{"localId":"u1","createdAt":"0"}]}'),
            new Response(200, [], '{"localId":"u1"}'),
        ], $requests);

        $partial = $auth->deleteUsers(['u1', 'u2']);
        $this->assertSame(1, $partial->successCount());
        $this->assertSame(1, $partial->failureCount());

        $allFailed = $auth->deleteUsers(['u1', 'u2']);
        $this->assertSame(0, $allFailed->successCount());
        $this->assertSame(2, $allFailed->failureCount());

        $this->assertSame('user@example.com', $auth->confirmPasswordReset('oob-code', 'new-secret'));
        $this->assertCount(5, $requests);
        $this->assertStringEndsWith('/accounts:update', $requests[4]->getUri()->getPath());
    }

    /**
     * @param non-empty-string|null $tenantId
     * @param list<Response|ConnectException> $responses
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

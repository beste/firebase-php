<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use Beste\Json;
use DateInterval;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Kreait\Firebase\Auth\CreateActionLink\FailedToCreateActionLink;
use Kreait\Firebase\Auth\CreateSessionCookie\FailedToCreateSessionCookie;
use Kreait\Firebase\Auth\SendActionLink\FailedToSendActionLink;
use Kreait\Firebase\Auth\SignIn\GuzzleHandler;
use Kreait\Firebase\Exception\Auth\EmailNotFound;
use Kreait\Firebase\Exception\Auth\ExpiredOobCode;
use Kreait\Firebase\Exception\Auth\InvalidOobCode;
use Kreait\Firebase\Exception\Auth\OperationNotAllowed;
use Kreait\Firebase\Exception\Auth\UserDisabled;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Exception\AuthException;
use Kreait\Firebase\Request\CreateUser;
use Kreait\Firebase\Request\UpdateUser;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function array_map;
use function in_array;
use function is_array;
use function is_string;
use function str_contains;
use function time;

use const JSON_FORCE_OBJECT;

/**
 * @internal
 */
final readonly class ApiClient
{
    private AuthResourceUrlBuilder $awareAuthResourceUrlBuilder;

    private AuthResourceUrlBuilder $authResourceUrlBuilder;

    /**
     * @param non-empty-string $projectId
     * @param non-empty-string|null $tenantId
     */
    public function __construct(
        private string $projectId,
        private ?string $tenantId,
        private ClientInterface $client,
        private GuzzleHandler $signInHandler,
        private ClockInterface $clock,
        private AuthApiExceptionConverter $errorHandler,
    ) {
        $this->awareAuthResourceUrlBuilder = $tenantId !== null
            ? AuthResourceUrlBuilder::forProjectAndTenant($projectId, $tenantId)
            : AuthResourceUrlBuilder::forProject($projectId);

        $this->authResourceUrlBuilder = AuthResourceUrlBuilder::create();
    }

    /**
     * @throws AuthException
     */
    public function createUser(CreateUser $request): ResponseInterface
    {
        return $this->requestApi($this->authResourceUrlBuilder->getUrl('/accounts:signUp'), Json::decode(Json::encode($request), true));
    }

    /**
     * @throws AuthException
     */
    public function updateUser(UpdateUser $request): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:update'), Json::decode(Json::encode($request), true));
    }

    /**
     * @param array<non-empty-string, mixed> $claims
     *
     * @throws AuthException
     */
    public function setCustomUserClaims(string $uid, array $claims): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:update'), [
            'localId' => $uid,
            'customAttributes' => Json::encode((object) $claims),
        ]);
    }

    /**
     * Returns a user for the given email address.
     *
     * @throws AuthException
     * @throws EmailNotFound
     */
    public function getUserByEmail(string $email): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:lookup'), ['email' => [$email]]);
    }

    /**
     * @throws AuthException
     */
    public function getUserByPhoneNumber(string $phoneNumber): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:lookup'), ['phoneNumber' => [$phoneNumber]]);
    }

    /**
     * @throws AuthException
     */
    public function getUserByProviderUid(string $providerId, string $uid): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:lookup'), [
            'federatedUserId' => [['providerId' => $providerId, 'rawId' => $uid]],
        ]);
    }

    /**
     * @throws AuthException
     */
    public function downloadAccount(?int $batchSize = null, ?string $nextPageToken = null): ResponseInterface
    {
        $urlParams = array_filter([
            'maxResults' => (string) ($batchSize ?? 1000),
            'nextPageToken' => (string) $nextPageToken,
        ], static fn(string $value): bool => $value !== '');

        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:batchGet', $urlParams));
    }

    /**
     * @throws AuthException
     */
    public function deleteUser(string $uid): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:delete'), ['localId' => $uid]);
    }

    /**
     * @param string[] $uids
     *
     * @throws AuthException
     */
    public function deleteUsers(array $uids, bool $forceDeleteEnabledUsers): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:batchDelete'), [
            'localIds' => $uids,
            'force' => $forceDeleteEnabledUsers,
        ]);
    }

    /**
     * @param string|list<non-empty-string> $uids
     *
     * @throws AuthException
     */
    public function getAccountInfo(string|array $uids): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:lookup'), [
            'localId' => is_array($uids) ? $uids : [$uids],
        ]);
    }

    /**
     * @throws AuthException
     */
    public function queryUsers(UserQuery $query): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:query'), Json::decode(Json::encode($query), true));
    }

    /**
     * @throws AuthException
     * @throws ExpiredOobCode
     * @throws InvalidOobCode
     * @throws OperationNotAllowed
     */
    public function verifyPasswordResetCode(#[SensitiveParameter] string $oobCode): ResponseInterface
    {
        return $this->requestApi($this->authResourceUrlBuilder->getUrl('/accounts:resetPassword'), ['oobCode' => $oobCode]);
    }

    /**
     * @throws AuthException
     * @throws ExpiredOobCode
     * @throws InvalidOobCode
     * @throws OperationNotAllowed
     * @throws UserDisabled
     */
    public function confirmPasswordReset(#[SensitiveParameter] string $oobCode, #[SensitiveParameter] string $newPassword): ResponseInterface
    {
        return $this->requestApi($this->authResourceUrlBuilder->getUrl('/accounts:resetPassword'), [
            'oobCode' => $oobCode,
            'newPassword' => $newPassword,
        ]);
    }

    /**
     * @throws AuthException
     */
    public function revokeRefreshTokens(string $uid): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:update'), [
            'localId' => $uid,
            'validSince' => (string) time(),
        ]);
    }

    /**
     * @param list<non-empty-string> $providers
     *
     * @throws AuthException
     */
    public function unlinkProvider(string $uid, array $providers): ResponseInterface
    {
        return $this->requestApi($this->awareAuthResourceUrlBuilder->getUrl('/accounts:update'), [
            'localId' => $uid,
            'deleteProvider' => array_map(strval(...), $providers),
        ]);
    }

    /**
     * @param positive-int|DateInterval $ttl
     */
    public function createSessionCookie(#[SensitiveParameter] string $idToken, int|DateInterval $ttl): string
    {
        $action = CreateSessionCookie::forIdToken($idToken, $this->tenantId, $ttl, $this->clock);
        $url = $this->awareAuthResourceUrlBuilder->getUrl(':createSessionCookie');

        try {
            $response = $this->sendJsonPost($url, [
                'idToken' => $action->idToken(),
                'validDuration' => $action->ttlInSeconds(),
            ]);
        } catch (ClientExceptionInterface $e) {
            throw new FailedToCreateSessionCookie($action, null, 'Connection error', 0, $e);
        }

        if ($response->getStatusCode() !== 200) {
            throw FailedToCreateSessionCookie::withActionAndResponse($action, $response);
        }

        try {
            $data = Json::decode((string) $response->getBody(), false);
        } catch (UnexpectedValueException $e) {
            throw new FailedToCreateSessionCookie($action, $response, 'Unable to parse the response data: '.$e->getMessage(), 0, $e);
        }

        $sessionCookie = $data instanceof stdClass ? ($data->sessionCookie ?? null) : null;

        if (!is_string($sessionCookie) || $sessionCookie === '') {
            throw new FailedToCreateSessionCookie($action, $response, 'The response did not contain a session cookie');
        }

        return $sessionCookie;
    }

    public function getEmailActionLink(string $type, string $email, ActionCodeSettings $actionCodeSettings, ?string $locale = null): string
    {
        $action = CreateActionLink::new($type, $email, $actionCodeSettings, $this->tenantId, $locale);
        $url = $this->awareAuthResourceUrlBuilder->getUrl('/accounts:sendOobCode');
        $headers = $locale !== null ? ['X-Firebase-Locale' => $locale] : [];

        try {
            $response = $this->sendJsonPost($url, [
                'requestType' => $action->type(),
                'email' => $action->email(),
                'returnOobLink' => true,
                ...$action->settings()->toArray(),
            ], $headers);
        } catch (ClientExceptionInterface $e) {
            throw new FailedToCreateActionLink(message: 'Failed to create action link: '.$e->getMessage(), previous: $e);
        }

        if ($response->getStatusCode() !== 200) {
            throw FailedToCreateActionLink::withActionAndResponse($action, $response);
        }

        try {
            $data = Json::decode((string) $response->getBody(), false);
        } catch (UnexpectedValueException $e) {
            throw new FailedToCreateActionLink(message: 'Unable to parse the response data: '.$e->getMessage(), previous: $e);
        }

        $actionCode = $data instanceof stdClass ? ($data->oobLink ?? null) : null;

        if (!is_string($actionCode) || $actionCode === '') {
            throw new FailedToCreateActionLink('The response did not contain an action link');
        }

        return $actionCode;
    }

    /**
     * TODO: Make that this method can be emulated.
     */
    public function sendEmailActionLink(string $type, string $email, ActionCodeSettings $actionCodeSettings, ?string $locale = null, #[SensitiveParameter] ?string $idToken = null): void
    {
        $createAction = CreateActionLink::new($type, $email, $actionCodeSettings, $this->tenantId, $locale);
        $sendAction = new SendActionLink($createAction, $locale);

        if ($idToken !== null) {
            $sendAction = $sendAction->withIdTokenString($idToken);
        }

        $data = [
            'requestType' => $sendAction->type(),
            'email' => $sendAction->email(),
            ...$sendAction->settings()->toArray(),
        ];

        if ($this->tenantId !== null) {
            $data['tenantId'] = $this->tenantId;
        }

        if ($idToken !== null) {
            $data['idToken'] = $idToken;
        }

        $headers = !in_array($locale, ['', null, '0'], true) ? ['X-Firebase-Locale' => $locale] : [];
        $url = $this->awareAuthResourceUrlBuilder->getUrl('/accounts:sendOobCode');

        try {
            $response = $this->sendJsonPost($url, $data, $headers);
        } catch (ClientExceptionInterface $e) {
            throw new FailedToSendActionLink(message: 'Failed to send action link: '.$e->getMessage(), previous: $e);
        }

        if ($response->getStatusCode() !== 200) {
            throw FailedToSendActionLink::withActionAndResponse($sendAction, $response);
        }
    }

    /**
     * TODO: Make that this method can be emulated.
     */
    public function handleSignIn(SignIn $action): SignInResult
    {
        if ($this->tenantId !== null) {
            $action = $action->withTenantId($this->tenantId);
        }

        return $this->signInHandler->handle($action);
    }

    /**
     * @param non-empty-string $url
     * @param array<string, mixed> $data
     * @param array<string, string> $extraHeaders
     *
     * @throws ClientExceptionInterface
     */
    private function sendJsonPost(string $url, #[SensitiveParameter] array $data, array $extraHeaders = []): ResponseInterface
    {
        $body = Utils::streamFor(Json::encode($data, JSON_FORCE_OBJECT));
        $headers = [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Length' => (string) $body->getSize(),
            ...$extraHeaders,
        ];

        return $this->client->send(new Request('POST', $url, $headers, $body), ['http_errors' => false]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws AuthException
     */
    private function requestApi(string $uri, #[SensitiveParameter] ?array $data = null): ResponseInterface
    {
        $options = [];
        $method = 'GET';

        if (!str_contains($uri, 'projects')) {
            $data['targetProjectId'] = $this->projectId;
        }

        if ($this->tenantId !== null && !str_contains($uri, 'tenants')) {
            $data['tenantId'] = $this->tenantId;
        }

        if (is_array($data) && $data !== []) {
            $method = 'POST';
            $options['json'] = $data;
        }

        $options['http_errors'] = true;

        try {
            $response = $this->client->request($method, $uri, $options);
        } catch (Throwable $e) {
            throw $this->errorHandler->convertException($e);
        }

        if ($response->getStatusCode() >= 400) {
            throw $this->errorHandler->convertException(RequestException::create(new Request($method, $uri), $response));
        }

        return $response;
    }
}

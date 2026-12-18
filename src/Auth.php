<?php

declare(strict_types=1);

namespace Kreait\Firebase;

use Beste\Json;
use DateInterval;
use DateTimeImmutable;
use Kreait\Firebase\Auth\ActionCodeSettings;
use Kreait\Firebase\Auth\ActionCodeSettings\ValidatedActionCodeSettings;
use Kreait\Firebase\Auth\ApiClient;
use Kreait\Firebase\Auth\CustomTokenViaGoogleCredentials;
use Kreait\Firebase\Auth\DeleteUsersRequest;
use Kreait\Firebase\Auth\DeleteUsersResult;
use Kreait\Firebase\Auth\Event\CustomUserClaimsChanged;
use Kreait\Firebase\Auth\Event\EmailActionLinkSent;
use Kreait\Firebase\Auth\Event\RefreshTokensRevoked;
use Kreait\Firebase\Auth\Event\UserCreated;
use Kreait\Firebase\Auth\Event\UserDeleted;
use Kreait\Firebase\Auth\Event\UsersDeleted;
use Kreait\Firebase\Auth\Event\UserUpdated;
use Kreait\Firebase\Auth\SendActionLink\FailedToSendActionLink;
use Kreait\Firebase\Auth\SignIn\FailedToSignIn;
use Kreait\Firebase\Auth\SignInAnonymously;
use Kreait\Firebase\Auth\SignInResult;
use Kreait\Firebase\Auth\SignInWithCustomToken;
use Kreait\Firebase\Auth\SignInWithEmailAndOobCode;
use Kreait\Firebase\Auth\SignInWithEmailAndPassword;
use Kreait\Firebase\Auth\SignInWithIdpCredentials;
use Kreait\Firebase\Auth\SignInWithRefreshToken;
use Kreait\Firebase\Auth\UserQuery;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Exception\Auth\AuthError;
use Kreait\Firebase\Exception\Auth\FailedToVerifySessionCookie;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Kreait\Firebase\Exception\Auth\RevokedSessionCookie;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\JWT\IdTokenVerifier;
use Kreait\Firebase\JWT\SessionCookieVerifier;
use Kreait\Firebase\JWT\Token\Parser;
use Kreait\Firebase\Request\CreateUser;
use Kreait\Firebase\Request\UpdateUser;
use Kreait\Firebase\Util\DT;
use Kreait\Firebase\Value\ClearTextPassword;
use Kreait\Firebase\Value\Email;
use Kreait\Firebase\Value\Uid;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\UnencryptedToken;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use Traversable;
use UnexpectedValueException;

use function array_fill_keys;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function assert;
use function get_debug_type;
use function is_array;
use function is_string;
use function property_exists;
use function strtolower;
use function trim;

/**
 * @internal
 *
 * @phpstan-import-type UserRecordResponseShape from UserRecord
 */
final readonly class Auth implements Contract\Auth
{
    private Parser $jwtParser;

    public function __construct(
        private ApiClient $client,
        private ?CustomTokenViaGoogleCredentials $tokenGenerator,
        private IdTokenVerifier $idTokenVerifier,
        private SessionCookieVerifier $sessionCookieVerifier,
        private ClockInterface $clock,
        private ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->jwtParser = new Parser(new JoseEncoder());
    }

    public function getUser(string $uid): UserRecord
    {
        $uid = Uid::fromString($uid)->value;

        return $this->getUsers([$uid])[$uid] ?? throw new UserNotFound("No user with uid '{$uid}' found.");
    }

    public function getUsers(array $uids): array
    {
        $uids = array_map(static fn(string $uid): string => Uid::fromString($uid)->value, $uids);

        $users = array_fill_keys($uids, null);

        $response = $this->client->getAccountInfo($uids);

        $data = $this->decodeResponse($response, 'users');
        $records = array_key_exists('users', $data) ? $data['users'] : [];

        if (!is_array($records) || !array_is_list($records)) {
            throw new AuthError('Expected API response field "users" to be a list.');
        }

        foreach ($records as $userData) {
            $userRecord = $this->userRecordFromResponseData($userData);
            $users[$userRecord->uid] = $userRecord;
        }

        return $users;
    }

    public function queryUsers(UserQuery|array $query): array
    {
        $userQuery = $query instanceof UserQuery ? $query : UserQuery::fromArray($query);

        $response = $this->client->queryUsers($userQuery);

        $data = $this->decodeResponse($response, 'userInfo');
        $records = array_key_exists('userInfo', $data) ? $data['userInfo'] : [];

        if (!is_array($records) || !array_is_list($records)) {
            throw new AuthError('Expected API response field "userInfo" to be a list.');
        }

        $users = [];

        foreach ($records as $userData) {
            $userRecord = $this->userRecordFromResponseData($userData);
            $users[$userRecord->uid] = $userRecord;
        }

        return $users;
    }

    public function listUsers(int $maxResults = 1000, int $batchSize = 1000): Traversable
    {
        $pageToken = null;
        $count = 0;

        if ($batchSize > $maxResults) {
            $batchSize = $maxResults;
        }

        do {
            $response = $this->client->downloadAccount($batchSize, $pageToken);
            $result = $this->decodeResponse($response, 'users');
            $records = array_key_exists('users', $result) ? $result['users'] : [];

            if (!is_array($records) || !array_is_list($records)) {
                throw new AuthError('Expected API response field "users" to be a list.');
            }

            foreach ($records as $userData) {
                yield $this->userRecordFromResponseData($userData);

                if (++$count === $maxResults) {
                    return;
                }
            }

            $pageToken = $result['nextPageToken'] ?? null;

            if ($pageToken !== null && !is_string($pageToken)) {
                throw new AuthError('Expected API response field "nextPageToken" to be a string.');
            }
        } while ($pageToken !== null && $pageToken !== '');
    }

    public function createUser(array|CreateUser $properties): UserRecord
    {
        $request = $properties instanceof CreateUser
            ? $properties
            : CreateUser::withProperties($properties);

        $response = $this->client->createUser($request);

        $user = $this->getUserRecordFromResponseAfterUserUpdate($response);

        $this->eventDispatcher?->dispatch(new UserCreated($user));

        return $user;
    }

    public function updateUser(string $uid, array|UpdateUser $properties): UserRecord
    {
        $request = $properties instanceof UpdateUser
            ? $properties
            : UpdateUser::withProperties($properties);

        $request = $request->withUid($uid);

        $response = $this->client->updateUser($request);

        $user = $this->getUserRecordFromResponseAfterUserUpdate($response);

        $this->eventDispatcher?->dispatch(new UserUpdated($user));

        return $user;
    }

    public function createUserWithEmailAndPassword(string $email, #[SensitiveParameter] string $password): UserRecord
    {
        return $this->createUser(
            CreateUser::new()
                ->withUnverifiedEmail($email)
                ->withClearTextPassword($password),
        );
    }

    public function getUserByEmail(string $email): UserRecord
    {
        $email = Email::fromString($email)->value;

        $response = $this->client->getUserByEmail($email);

        return $this->getFirstUserRecordFromUserListResponse($response)
            ?? throw new UserNotFound("No user with email '{$email}' found.");
    }

    public function getUserByPhoneNumber(string $phoneNumber): UserRecord
    {
        $response = $this->client->getUserByPhoneNumber($phoneNumber);

        return $this->getFirstUserRecordFromUserListResponse($response)
            ?? throw new UserNotFound("No user with phone number '{$phoneNumber}' found.");
    }

    public function getUserByProviderUid(string $providerId, string $providerUid): UserRecord
    {
        $response = $this->client->getUserByProviderUid($providerId, $providerUid);

        return $this->getFirstUserRecordFromUserListResponse($response)
            ?? throw new UserNotFound("No user with federated account ID '{$providerId}:{$providerUid}' found.");
    }

    public function createAnonymousUser(): UserRecord
    {
        return $this->createUser(CreateUser::new());
    }

    public function changeUserPassword(string $uid, #[SensitiveParameter] string $newPassword): UserRecord
    {
        return $this->updateUser($uid, UpdateUser::new()->withClearTextPassword($newPassword));
    }

    public function changeUserEmail(string $uid, string $newEmail): UserRecord
    {
        return $this->updateUser($uid, UpdateUser::new()->withEmail($newEmail));
    }

    public function enableUser(string $uid): UserRecord
    {
        return $this->updateUser($uid, UpdateUser::new()->markAsEnabled());
    }

    public function disableUser(string $uid): UserRecord
    {
        return $this->updateUser($uid, UpdateUser::new()->markAsDisabled());
    }

    public function deleteUser(string $uid): void
    {
        $uid = Uid::fromString($uid)->value;

        try {
            $this->client->deleteUser($uid);
        } catch (UserNotFound) {
            throw new UserNotFound("No user with uid '{$uid}' found.");
        }

        $this->eventDispatcher?->dispatch(new UserDeleted($uid));
    }

    public function deleteUsers(iterable $uids, bool $forceDeleteEnabledUsers = false): DeleteUsersResult
    {
        $request = DeleteUsersRequest::withUids($uids, $forceDeleteEnabledUsers);

        $response = $this->client->deleteUsers(
            $request->uids(),
            $request->enabledUsersShouldBeForceDeleted(),
        );

        $result = DeleteUsersResult::fromRequestAndResponse($request, $response);

        $this->eventDispatcher?->dispatch(new UsersDeleted($request->uids(), $result));

        return $result;
    }

    public function getEmailActionLink(string $type, string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): string
    {
        $email = Email::fromString($email)->value;
        $actionCodeSettings = $this->normalizeActionCodeSettings($actionCodeSettings);

        return $this->client->getEmailActionLink($type, $email, $actionCodeSettings, $locale);
    }

    public function sendEmailActionLink(string $type, string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): void
    {
        $email = Email::fromString($email)->value;
        $actionCodeSettings = $this->normalizeActionCodeSettings($actionCodeSettings);

        $idToken = null;

        if (strtolower($type) === 'verify_email') {
            // The Firebase API expects an ID token for the user belonging to this email address
            // see https://github.com/firebase/firebase-js-sdk/issues/1958
            try {
                $user = $this->getUserByEmail($email);
                $signInResult = $this->signInAsUser($user);
            } catch (Throwable $e) {
                throw new FailedToSendActionLink(message: $e->getMessage(), previous: $e);
            }

            $idToken = $signInResult->idToken();
            if ($idToken === null) {
                throw new FailedToSendActionLink("Failed to send action link: Unable to retrieve ID token for user assigned to email {$email}");
            }
        }

        $this->client->sendEmailActionLink($type, $email, $actionCodeSettings, $locale, $idToken);

        $this->eventDispatcher?->dispatch(new EmailActionLinkSent($type, $email, $locale));
    }

    public function getEmailVerificationLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): string
    {
        return $this->getEmailActionLink('VERIFY_EMAIL', $email, $actionCodeSettings, $locale);
    }

    public function sendEmailVerificationLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): void
    {
        $this->sendEmailActionLink('VERIFY_EMAIL', $email, $actionCodeSettings, $locale);
    }

    public function getPasswordResetLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): string
    {
        return $this->getEmailActionLink('PASSWORD_RESET', $email, $actionCodeSettings, $locale);
    }

    public function sendPasswordResetLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): void
    {
        $this->sendEmailActionLink('PASSWORD_RESET', $email, $actionCodeSettings, $locale);
    }

    public function getSignInWithEmailLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): string
    {
        return $this->getEmailActionLink('EMAIL_SIGNIN', $email, $actionCodeSettings, $locale);
    }

    public function sendSignInWithEmailLink(string $email, ActionCodeSettings|array|null $actionCodeSettings = null, ?string $locale = null): void
    {
        $this->sendEmailActionLink('EMAIL_SIGNIN', $email, $actionCodeSettings, $locale);
    }

    public function setCustomUserClaims(string $uid, ?array $claims): void
    {
        $uid = Uid::fromString($uid)->value;
        $claims ??= [];

        $this->client->setCustomUserClaims($uid, $claims);

        $this->eventDispatcher?->dispatch(new CustomUserClaimsChanged($uid, $claims));
    }

    public function createCustomToken(string $uid, array $claims = [], int|DateInterval|string $ttl = 3600): UnencryptedToken
    {
        if (!($this->tokenGenerator instanceof CustomTokenViaGoogleCredentials)) {
            throw new AuthError('Custom Token Generation is disabled because the current credentials do not permit it');
        }

        $uid = Uid::fromString($uid)->value;

        if (!($ttl instanceof DateInterval)) {
            try {
                $ttl = new DateInterval(sprintf('PT%sS', $ttl));
            } catch (Throwable $e) {
                throw new InvalidArgumentException('Invalid TTL value given: '.$e->getMessage());
            }
        }

        $expiresAt = $this->clock->now()->add($ttl);

        $token = $this->tokenGenerator->createCustomToken($uid, $claims, $expiresAt);

        assert($token instanceof UnencryptedToken);

        return $token;
    }

    public function parseToken(#[SensitiveParameter] string $tokenString): UnencryptedToken
    {
        try {
            $parsedToken = $this->jwtParser->parse($tokenString);
            assert($parsedToken instanceof UnencryptedToken);
        } catch (Throwable $e) {
            throw new InvalidArgumentException('The given token could not be parsed: '.$e->getMessage());
        }

        return $parsedToken;
    }

    public function verifyIdToken(#[SensitiveParameter] Token|string $idToken, bool $checkIfRevoked = false, ?int $leewayInSeconds = null): UnencryptedToken
    {
        $verifier = $this->idTokenVerifier;

        $idTokenString = is_string($idToken) ? $idToken : $idToken->toString();

        try {
            if ($leewayInSeconds !== null) {
                $verifier->verifyIdTokenWithLeeway($idTokenString, $leewayInSeconds);
            } else {
                $verifier->verifyIdToken($idTokenString);
            }
        } catch (Throwable $e) {
            throw new FailedToVerifyToken($e->getMessage());
        }

        $verifiedToken = $this->parseToken($idTokenString);

        if (!$checkIfRevoked) {
            return $verifiedToken;
        }

        $userId = $verifiedToken->claims()->get('sub');
        assert(is_string($userId) && $userId !== ''); // It's safe to assume that the 'sub' claim is always a string

        try {
            $user = $this->getUser($userId);
        } catch (Throwable $e) {
            throw new FailedToVerifyToken("Error while getting the token's user: {$e->getMessage()}", 0, $e);
        }

        if ($this->userSessionHasBeenRevoked($verifiedToken, $user, $leewayInSeconds)) {
            throw new RevokedIdToken($verifiedToken);
        }

        return $verifiedToken;
    }

    public function verifySessionCookie(#[SensitiveParameter] string $sessionCookie, bool $checkIfRevoked = false, ?int $leewayInSeconds = null): UnencryptedToken
    {
        $verifier = $this->sessionCookieVerifier;

        try {
            if ($leewayInSeconds !== null) {
                $verifier->verifySessionCookieWithLeeway($sessionCookie, $leewayInSeconds);
            } else {
                $verifier->verifySessionCookie($sessionCookie);
            }
        } catch (Throwable $e) {
            throw new FailedToVerifySessionCookie($e->getMessage());
        }

        $verifiedSessionCookie = $this->parseToken($sessionCookie);

        if (!$checkIfRevoked) {
            return $verifiedSessionCookie;
        }

        $userId = $verifiedSessionCookie->claims()->get('sub');
        assert(is_string($userId) && $userId !== ''); // It's safe to assume that the 'sub' claim is always a string

        try {
            $user = $this->getUser($userId);
        } catch (Throwable $e) {
            throw new FailedToVerifySessionCookie("Error while getting the session cookie's user: {$e->getMessage()}", 0, $e);
        }

        if ($this->userSessionHasBeenRevoked($verifiedSessionCookie, $user, $leewayInSeconds)) {
            throw new RevokedSessionCookie($verifiedSessionCookie);
        }

        return $verifiedSessionCookie;
    }

    public function verifyPasswordResetCode(#[SensitiveParameter] string $oobCode): string
    {
        return $this->extractEmailFromResponse($this->client->verifyPasswordResetCode($oobCode));
    }

    public function confirmPasswordReset(#[SensitiveParameter] string $oobCode, #[SensitiveParameter] string $newPassword, bool $invalidatePreviousSessions = true): string
    {
        $newPassword = ClearTextPassword::fromString($newPassword)->value;
        $email = $this->extractEmailFromResponse($this->client->confirmPasswordReset($oobCode, $newPassword));

        if ($invalidatePreviousSessions) {
            $this->revokeRefreshTokens($this->getUserByEmail($email)->uid);
        }

        return $email;
    }

    public function revokeRefreshTokens(string $uid): void
    {
        $uid = Uid::fromString($uid)->value;

        $this->client->revokeRefreshTokens($uid);

        $this->eventDispatcher?->dispatch(new RefreshTokensRevoked($uid));
    }

    public function unlinkProvider(string $uid, array|string $provider): UserRecord
    {
        $uid = Uid::fromString($uid)->value;

        $provider = array_map(strval(...), (array) $provider);

        $response = $this->client->unlinkProvider($uid, $provider);

        $user = $this->getUserRecordFromResponseAfterUserUpdate($response);

        $this->eventDispatcher?->dispatch(new UserUpdated($user));

        return $user;
    }

    public function signInAsUser(UserRecord|string $user, ?array $claims = null): SignInResult
    {
        $claims ??= [];
        $uid = $user instanceof UserRecord ? $user->uid : $user;

        try {
            $customToken = $this->createCustomToken($uid, $claims);
        } catch (Throwable $e) {
            throw FailedToSignIn::fromPrevious($e);
        }

        return $this->client->handleSignIn(SignInWithCustomToken::fromValue($customToken->toString()));
    }

    public function signInWithCustomToken(#[SensitiveParameter] Token|string $token): SignInResult
    {
        $token = $token instanceof Token ? $token->toString() : $token;

        $action = SignInWithCustomToken::fromValue($token);

        return $this->client->handleSignIn($action);
    }

    public function signInWithRefreshToken(#[SensitiveParameter] string $refreshToken): SignInResult
    {
        return $this->client->handleSignIn(SignInWithRefreshToken::fromValue($refreshToken));
    }

    public function signInWithEmailAndPassword(string $email, #[SensitiveParameter] string $clearTextPassword): SignInResult
    {
        $email = Email::fromString($email)->value;
        $clearTextPassword = ClearTextPassword::fromString($clearTextPassword)->value;

        return $this->client->handleSignIn(SignInWithEmailAndPassword::fromValues($email, $clearTextPassword));
    }

    public function signInWithEmailAndOobCode(string $email, #[SensitiveParameter] string $oobCode): SignInResult
    {
        $email = Email::fromString($email)->value;

        return $this->client->handleSignIn(SignInWithEmailAndOobCode::fromValues($email, $oobCode));
    }

    public function signInAnonymously(): SignInResult
    {
        $result = $this->client->handleSignIn(SignInAnonymously::new());

        if ($result->idToken() !== null) {
            return $result;
        }

        $uid = $result->firebaseUserId();
        if ($uid !== null) {
            return $this->signInAsUser($uid);
        }

        throw new FailedToSignIn('Failed to sign in anonymously: No ID token or UID available');
    }

    public function signInWithIdpAccessToken(string $provider, #[SensitiveParameter] Token|string $accessToken, ?string $redirectUrl = null, #[SensitiveParameter] ?string $oauthTokenSecret = null, #[SensitiveParameter] ?string $linkingIdToken = null, #[SensitiveParameter] ?string $rawNonce = null): SignInResult
    {
        $accessToken = $accessToken instanceof Token ? $accessToken->toString() : $accessToken;
        $action = $oauthTokenSecret === null
            ? SignInWithIdpCredentials::withAccessToken($provider, $accessToken)
            : SignInWithIdpCredentials::withAccessTokenAndOauthTokenSecret($provider, $accessToken, $oauthTokenSecret);

        return $this->signInWithIdp($action, $redirectUrl, $linkingIdToken, $rawNonce);
    }

    public function signInWithIdpIdToken(string $provider, #[SensitiveParameter] Token|string $idToken, ?string $redirectUrl = null, #[SensitiveParameter] ?string $linkingIdToken = null, #[SensitiveParameter] ?string $rawNonce = null): SignInResult
    {
        $idToken = $idToken instanceof Token ? $idToken->toString() : $idToken;
        $action = SignInWithIdpCredentials::withIdToken($provider, $idToken);

        return $this->signInWithIdp($action, $redirectUrl, $linkingIdToken, $rawNonce);
    }

    private function signInWithIdp(
        #[SensitiveParameter]
        SignInWithIdpCredentials $action,
        ?string $redirectUrl,
        #[SensitiveParameter]
        ?string $linkingIdToken,
        #[SensitiveParameter]
        ?string $rawNonce,
    ): SignInResult {
        if ($linkingIdToken !== null) {
            $action = $action->withLinkingIdToken($linkingIdToken);
        }

        if ($rawNonce !== null) {
            $action = $action->withRawNonce($rawNonce);
        }

        return $this->client->handleSignIn($action->withRequestUri(trim($redirectUrl ?? 'http://localhost')));
    }

    public function createSessionCookie(#[SensitiveParameter] Token|string $idToken, DateInterval|int $ttl): string
    {
        if ($idToken instanceof Token) {
            $idToken = $idToken->toString();
        }

        return $this->client->createSessionCookie($idToken, $ttl);
    }

    /**
     * Gets the user ID from the response and queries a full UserRecord object for it.
     *
     * @throws Exception\AuthException
     * @throws Exception\FirebaseException
     */
    private function getUserRecordFromResponseAfterUserUpdate(ResponseInterface $response): UserRecord
    {
        $responseData = $this->decodeResponse($response);
        $localId = $responseData['localId'] ?? null;

        if (!is_string($localId) || $localId === '') {
            throw new AuthError('Expected API response to contain a field "localId" being a non-empty string, got: '.get_debug_type($localId));
        }

        return $this->getUser($localId);
    }

    /**
     * @param non-negative-int|null $leewayInSeconds
     */
    private function userSessionHasBeenRevoked(UnencryptedToken $verifiedToken, UserRecord $user, ?int $leewayInSeconds = null): bool
    {
        // The timestamp, in seconds, which marks a boundary, before which Firebase ID token are considered revoked.
        $validSince = $user->tokensValidAfterTime;

        if (!($validSince instanceof DateTimeImmutable)) {
            // The user hasn't logged in yet, so there's nothing to revoke
            return false;
        }

        $tokenAuthenticatedAt = DT::toUTCDateTimeImmutable($verifiedToken->claims()->get('auth_time'));

        if ($leewayInSeconds !== null) {
            $tokenAuthenticatedAt = $tokenAuthenticatedAt->modify('-'.$leewayInSeconds.' seconds');
        }

        return $tokenAuthenticatedAt->getTimestamp() < $validSince->getTimestamp();
    }

    /**
     * @param ActionCodeSettings|array<non-empty-string, mixed>|null $actionCodeSettings
     */
    private function normalizeActionCodeSettings(ActionCodeSettings|array|null $actionCodeSettings): ActionCodeSettings
    {
        return match (true) {
            $actionCodeSettings === null => ValidatedActionCodeSettings::empty(),
            $actionCodeSettings instanceof ActionCodeSettings => $actionCodeSettings,
            default => ValidatedActionCodeSettings::fromArray($actionCodeSettings),
        };
    }

    /**
     * @return non-empty-string
     */
    private function extractEmailFromResponse(ResponseInterface $response): string
    {
        $responseData = $this->decodeResponse($response);
        $email = $responseData['email'] ?? null;

        if (!is_string($email) || $email === '') {
            throw new AuthError('Expected API response to contain a field "email" being a non-empty string, got: '.get_debug_type($email));
        }

        return $email;
    }

    private function getFirstUserRecordFromUserListResponse(ResponseInterface $response): ?UserRecord
    {
        $data = $this->decodeResponse($response, 'users');

        if (!array_key_exists('users', $data)) {
            return null;
        }

        if (!is_array($data['users']) || !array_is_list($data['users'])) {
            throw new AuthError('Expected API response field "users" to be a list.');
        }

        if ($data['users'] === []) {
            return null;
        }

        return $this->userRecordFromResponseData($data['users'][0]);
    }

    /**
     * @param non-empty-string|null $listField
     *
     * @throws AuthError
     *
     * @return array<mixed>
     */
    private function decodeResponse(ResponseInterface $response, ?string $listField = null): array
    {
        $body = (string) $response->getBody();

        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw new AuthError('Unable to parse the response data: '.$e->getMessage(), previous: $e);
        }

        if (!($decoded instanceof stdClass)) {
            throw new AuthError('Unable to parse the response data: expected a JSON object');
        }

        if ($listField !== null && property_exists($decoded, $listField)) {
            if (!is_array($decoded->{$listField})) {
                throw new AuthError("Expected API response field \"{$listField}\" to be a list.");
            }

            foreach ($decoded->{$listField} as $entry) {
                if (!($entry instanceof stdClass) || !isset($entry->mfaInfo)) {
                    continue;
                }

                if (!is_array($entry->mfaInfo)) {
                    throw new AuthError('Expected user record field "mfaInfo" to be a list.');
                }

                if ($entry->mfaInfo !== [] && !($entry->mfaInfo[0] instanceof stdClass)) {
                    throw new AuthError('Expected user record "mfaInfo" entry to be a JSON object.');
                }
            }
        }

        return Json::decode($body, true);
    }

    /**
     * @throws AuthError
     */
    private function userRecordFromResponseData(mixed $userData): UserRecord
    {
        if (!is_array($userData)) {
            throw new AuthError('Expected user record data to be an array.');
        }

        try {
            /** @var UserRecordResponseShape $userData */
            return UserRecord::fromResponseData($userData);
        } catch (AuthError $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AuthError('Unable to parse user record data: '.$e->getMessage(), previous: $e);
        }
    }
}

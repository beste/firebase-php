<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth\SignIn;

use Beste\Json;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Kreait\Firebase\Auth\AuthResourceUrlBuilder;
use Kreait\Firebase\Auth\IsTenantAware;
use Kreait\Firebase\Auth\SignIn;
use Kreait\Firebase\Auth\SignInAnonymously;
use Kreait\Firebase\Auth\SignInResult;
use Kreait\Firebase\Auth\SignInWithCustomToken;
use Kreait\Firebase\Auth\SignInWithEmailAndOobCode;
use Kreait\Firebase\Auth\SignInWithEmailAndPassword;
use Kreait\Firebase\Auth\SignInWithIdpCredentials;
use Kreait\Firebase\Auth\SignInWithRefreshToken;
use Kreait\Firebase\Util;
use Psr\Http\Client\ClientExceptionInterface;
use SensitiveParameter;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function http_build_query;
use function property_exists;

use const JSON_FORCE_OBJECT;

/**
 * @internal
 */
final readonly class GuzzleHandler
{
    private const array DEFAULT_HEADERS = [
        'Content-Type' => 'application/json; charset=UTF-8',
    ];

    public function __construct(
        private string $projectId,
        private ClientInterface $client,
    ) {
    }

    public function handle(SignIn $action): SignInResult
    {
        $request = $this->createApiRequest($action);

        try {
            $response = $this->client->send($request, ['http_errors' => false]);
        } catch (ClientExceptionInterface $e) {
            throw FailedToSignIn::fromPrevious($e);
        }

        if ($response->getStatusCode() !== 200) {
            throw FailedToSignIn::withActionAndResponse($action, $response);
        }

        $body = (string) $response->getBody();

        try {
            $decoded = Json::decode($body, false);
        } catch (UnexpectedValueException $e) {
            throw FailedToSignIn::fromPrevious($e);
        }

        if (!($decoded instanceof stdClass)) {
            throw new FailedToSignIn('Sign in failed: Unable to parse the response data: expected a JSON object');
        }

        foreach (['idToken', 'id_token', 'accessToken', 'access_token', 'refreshToken', 'refresh_token', 'expiresIn', 'expires_in'] as $field) {
            if (property_exists($decoded, $field) && $decoded->{$field} === null) {
                throw new FailedToSignIn("Sign in failed: Expected \"{$field}\" to be non-null.");
            }
        }

        try {
            return SignInResult::fromData(Json::decode($body, true));
        } catch (Throwable $e) {
            throw FailedToSignIn::fromPrevious($e);
        }
    }

    private function createApiRequest(SignIn $action): Request
    {
        return match (true) {
            $action instanceof SignInAnonymously => $this->createJsonRequest('/accounts:signUp', $action),
            $action instanceof SignInWithCustomToken => $this->createJsonRequest('/accounts:signInWithCustomToken', $action, [
                'token' => $action->customToken(),
            ]),
            $action instanceof SignInWithEmailAndPassword => $this->createJsonRequest('/accounts:signInWithPassword', $action, [
                'email' => $action->email(),
                'password' => $action->clearTextPassword(),
            ]),
            $action instanceof SignInWithEmailAndOobCode => $this->createJsonRequest('/accounts:signInWithEmailLink', $action, [
                'email' => $action->email(),
                'oobCode' => $action->oobCode(),
            ]),
            $action instanceof SignInWithIdpCredentials => $this->idpCredentials($action),
            $action instanceof SignInWithRefreshToken => $this->refreshToken($action),
            default => throw new FailedToSignIn(self::class.' does not support '.$action::class),
        };
    }

    private function idpCredentials(SignInWithIdpCredentials $action): Request
    {
        $postBody = array_filter([
            'access_token' => $action->accessToken(),
            'id_token' => $action->idToken(),
            'providerId' => $action->provider(),
            'oauth_token_secret' => $action->oauthTokenSecret(),
            'nonce' => $action->rawNonce(),
        ], static fn(?string $value): bool => $value !== null);

        $extraBody = array_filter([
            'postBody' => http_build_query($postBody),
            'returnIdpCredential' => true,
            'requestUri' => $action->requestUri(),
            'idToken' => $action->linkingIdToken(),
        ], static fn(mixed $value): bool => $value !== null);

        return $this->createJsonRequest('/accounts:signInWithIdp', $action, $extraBody);
    }

    private function refreshToken(SignInWithRefreshToken $action): Request
    {
        $body = Query::build([
            'grant_type' => 'refresh_token',
            'refresh_token' => $action->refreshToken(),
        ]);

        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ];

        $emulatorHost = Util::authEmulatorHost();
        $url = $emulatorHost !== null
            // The emulator host requires an api key query parameter.
            ? "http://{$emulatorHost}/securetoken.googleapis.com/v1/token?key=any"
            : 'https://securetoken.googleapis.com/v1/token';

        return new Request('POST', $url, $headers, $body);
    }

    /**
     * @param non-empty-string $path
     * @param array<non-empty-string, mixed> $extraBody
     */
    private function createJsonRequest(string $path, #[SensitiveParameter] SignIn $action, #[SensitiveParameter] array $extraBody = []): Request
    {
        $body = [
            'returnSecureToken' => true,
            'targetProjectId' => $this->projectId,
        ];

        $tenantId = $action->tenantId();
        if ($action instanceof IsTenantAware && $tenantId !== null) {
            $body['tenantId'] = $tenantId;
        }

        $body = [...$body, ...$extraBody];

        return new Request(
            'POST',
            AuthResourceUrlBuilder::create()->getUrl($path),
            self::DEFAULT_HEADERS,
            Utils::streamFor(Json::encode($body, JSON_FORCE_OBJECT)),
        );
    }
}

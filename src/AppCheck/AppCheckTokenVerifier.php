<?php

declare(strict_types=1);

namespace Kreait\Firebase\AppCheck;

use Firebase\JWT\CachedKeySet;
use Firebase\JWT\JWT;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckReplayProtection;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckToken;
use Kreait\Firebase\Exception\AppCheck\InvalidAppCheckToken;
use LogicException;
use SensitiveParameter;
use Throwable;

use function array_key_exists;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function str_starts_with;

/**
 * @internal
 */
final readonly class AppCheckTokenVerifier
{
    private const string APP_CHECK_ISSUER_PREFIX = 'https://firebaseappcheck.googleapis.com/';

    /**
     * @param non-empty-string $projectId
     */
    public function __construct(
        private string $projectId,
        private CachedKeySet $keySet,
        private ApiClient $apiClient,
    ) {
    }

    /**
     * Verifies the format and signature of a Firebase App Check token.
     *
     * @param string $token the Firebase Auth JWT token to verify
     * @param bool $consume whether the token should be consumed for replay protection
     *
     * @throws FailedToVerifyAppCheckToken if the token could not be verified
     * @throws FailedToVerifyAppCheckReplayProtection if replay protection could not be verified
     * @throws InvalidAppCheckToken if the token is invalid
     */
    public function verifyToken(#[SensitiveParameter] string $token, bool $consume = false): VerifyAppCheckTokenResponse
    {
        $decodedToken = $this->decodeJwt($token);

        $alreadyConsumed = null;

        if ($consume) {
            try {
                $alreadyConsumed = $this->apiClient->verifyReplayProtection($token, $this->projectId);
            } catch (Throwable $e) {
                throw new FailedToVerifyAppCheckReplayProtection(
                    message: 'Unable to verify App Check token replay protection: '.$e->getMessage(),
                    previous: $e,
                );
            }
        }

        return new VerifyAppCheckTokenResponse($decodedToken->app_id, $decodedToken, $alreadyConsumed);
    }

    /**
     * @param string $token the Firebase App Check JWT token to decode
     *
     * @throws FailedToVerifyAppCheckToken if the token could not be verified
     * @throws InvalidAppCheckToken if the token is invalid
     */
    private function decodeJwt(#[SensitiveParameter] string $token): DecodedAppCheckToken
    {
        try {
            $payload = (array) JWT::decode($token, $this->keySet);
        } catch (LogicException $e) {
            throw new InvalidAppCheckToken(message: $e->getMessage());
        } catch (Throwable $e) {
            throw new FailedToVerifyAppCheckToken(message: $e->getMessage());
        }

        $exp = $payload['exp'] ?? null;
        if (!is_int($exp)) {
            throw new FailedToVerifyAppCheckToken('The App Check token must contain an integer "exp" claim.');
        }

        $iat = $payload['iat'] ?? null;
        if (!is_int($iat)) {
            throw new FailedToVerifyAppCheckToken('The App Check token must contain an integer "iat" claim.');
        }

        $sub = $payload['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new FailedToVerifyAppCheckToken('The App Check token must contain a non-empty "sub" claim.');
        }

        $iss = $payload['iss'] ?? null;
        if (!is_string($iss) || !str_starts_with($iss, self::APP_CHECK_ISSUER_PREFIX)) {
            throw new FailedToVerifyAppCheckToken('The provided App Check token has incorrect "iss" (issuer) claim.');
        }

        $aud = $payload['aud'] ?? null;
        if (!is_array($aud)) {
            throw new FailedToVerifyAppCheckToken('The "aud" claim must include the project ID.');
        }

        $audiences = [];
        foreach ($aud as $audience) {
            if (!is_string($audience)) {
                throw new FailedToVerifyAppCheckToken('The "aud" claim must be a list of strings.');
            }

            $audiences[] = $audience;
        }

        if (!in_array('projects/'.$this->projectId, $audiences, true)) {
            throw new FailedToVerifyAppCheckToken('The "aud" claim must include the project ID.');
        }

        $data = [
            'aud' => $audiences,
            'exp' => $exp,
            'iat' => $iat,
            'iss' => $iss,
            'sub' => $sub,
        ];

        if (array_key_exists('app_id', $payload)) {
            if (!is_string($payload['app_id']) || $payload['app_id'] === '') {
                throw new FailedToVerifyAppCheckToken('The "app_id" claim must be a non-empty string.');
            }

            $data['app_id'] = $payload['app_id'];
        }

        return DecodedAppCheckToken::fromArray($data);
    }
}

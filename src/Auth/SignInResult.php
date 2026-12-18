<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\JWT\Token\Parser;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\UnencryptedToken;
use SensitiveParameter;

use function array_key_exists;
use function assert;
use function ctype_digit;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function property_exists;

final class SignInResult
{
    /**
     * @var non-empty-string|null
     */
    private ?string $idToken = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $accessToken = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $refreshToken = null;

    /**
     * @var positive-int|null
     */
    private ?int $ttl = null;

    /**
     * @var array<non-empty-string, mixed>
     */
    private array $data = [];

    /**
     * @var non-empty-string|null
     */
    private ?string $firebaseUserId = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $tenantId = null;

    private ?UnencryptedToken $parsedIdToken = null;

    private function __construct()
    {
    }

    /**
     * @param array<non-empty-string, mixed> $data
     */
    public static function fromData(#[SensitiveParameter] array $data): self
    {
        $instance = new self();

        $rawExpiresIn = $data['expiresIn'] ?? $data['expires_in'] ?? null;

        if ($rawExpiresIn !== null) {
            if ((!is_int($rawExpiresIn) || $rawExpiresIn < 0) && (!is_string($rawExpiresIn) || !ctype_digit($rawExpiresIn))) {
                throw new InvalidArgumentException('Expected "expiresIn" to be a non-negative integer.');
            }

            $expiresIn = (int) $rawExpiresIn;

            if ($expiresIn > 0) {
                $instance->ttl = $expiresIn;
            }
        }

        $instance->idToken = self::extractOptionalToken($data, 'idToken', 'id_token');
        $instance->accessToken = self::extractOptionalToken($data, 'accessToken', 'access_token');
        $instance->refreshToken = self::extractOptionalToken($data, 'refreshToken', 'refresh_token');
        $instance->data = $data;

        return $instance;
    }

    /**
     * @param array<non-empty-string, mixed> $data
     * @param non-empty-string $primaryKey
     * @param non-empty-string $secondaryKey
     *
     * @return non-empty-string|null
     */
    private static function extractOptionalToken(#[SensitiveParameter] array $data, string $primaryKey, string $secondaryKey): ?string
    {
        $value = $data[$primaryKey] ?? $data[$secondaryKey] ?? null;

        if ($value === null) {
            return null;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException("Expected \"{$primaryKey}\" to be a non-empty string.");
        }

        return $value;
    }

    /**
     * @return non-empty-string|null
     */
    public function idToken(): ?string
    {
        return $this->idToken;
    }

    /**
     * @return non-empty-string|null
     */
    public function firebaseUserId(): ?string
    {
        if ($this->firebaseUserId !== null) {
            return $this->firebaseUserId;
        }

        $idToken = $this->parsedIdToken();

        if ($idToken instanceof UnencryptedToken) {
            foreach (['sub', 'localId', 'user_id'] as $claim) {
                $uid = $idToken->claims()->get($claim, false);
                if (is_string($uid) && $uid !== '') {
                    return $this->firebaseUserId = $uid;
                }
            }
        }

        $localId = $this->data['localId'] ?? null;
        if (is_string($localId) && $localId !== '') {
            return $this->firebaseUserId = $localId;
        }

        return null;
    }

    /**
     * @return non-empty-string|null
     */
    public function firebaseTenantId(): ?string
    {
        if ($this->tenantId !== null) {
            return $this->tenantId;
        }

        $firebaseClaims = $this->parsedIdToken()?->claims()->get('firebase');

        if (is_object($firebaseClaims) && property_exists($firebaseClaims, 'tenant')) {
            return $this->tenantId = $firebaseClaims->tenant;
        }

        if (is_array($firebaseClaims) && array_key_exists('tenant', $firebaseClaims)) {
            return $this->tenantId = $firebaseClaims['tenant'];
        }

        return null;
    }

    /**
     * @return non-empty-string|null
     */
    public function accessToken(): ?string
    {
        return $this->accessToken;
    }

    /**
     * @return non-empty-string|null
     */
    public function refreshToken(): ?string
    {
        return $this->refreshToken;
    }

    /**
     * @return positive-int|null
     */
    public function ttl(): ?int
    {
        return $this->ttl;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    public function asTokenResponse(): array
    {
        return [
            'token_type' => 'Bearer',
            'access_token' => $this->accessToken,
            'id_token' => $this->idToken,
            'refresh_token' => $this->refreshToken,
            'expires_in' => $this->ttl,
        ];
    }

    private function parsedIdToken(): ?UnencryptedToken
    {
        if ($this->idToken === null) {
            return null;
        }

        if (!($this->parsedIdToken instanceof UnencryptedToken)) {
            $parsed = (new Parser(new JoseEncoder()))->parse($this->idToken);
            assert($parsed instanceof UnencryptedToken);
            $this->parsedIdToken = $parsed;
        }

        return $this->parsedIdToken;
    }
}

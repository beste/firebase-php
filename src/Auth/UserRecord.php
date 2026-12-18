<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth;

use Beste\Json;
use DateTimeImmutable;
use Kreait\Firebase\Exception\Auth\AuthError;
use Kreait\Firebase\Util\DT;
use stdClass;
use UnexpectedValueException;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function is_array;
use function is_int;
use function is_string;

/**
 * @phpstan-import-type ProviderUserInfoResponseShape from UserInfo
 * @phpstan-import-type UserMetadataResponseShape from UserMetaData
 * @phpstan-import-type MfaInfoResponseShape from MfaInfo
 *
 * @phpstan-type UserRecordResponseShape array{
 *     localId: non-empty-string,
 *     email?: non-empty-string,
 *     emailVerified?: bool,
 *     displayName?: non-empty-string,
 *     photoUrl?: non-empty-string,
 *     phoneNumber?: non-empty-string,
 *     disabled?: bool,
 *     passwordHash?: non-empty-string,
 *     salt?: non-empty-string,
 *     customAttributes?: non-empty-string,
 *     tenantId?: non-empty-string,
 *     providerUserInfo?: list<ProviderUserInfoResponseShape>,
 *     mfaInfo?: list<MfaInfoResponseShape>,
 *     createdAt: non-empty-string,
 *     lastLoginAt?: non-empty-string,
 *     passwordUpdatedAt?: non-empty-string,
 *     lastRefreshAt?: non-empty-string,
 *     validSince?: non-empty-string
 * }
 */
final readonly class UserRecord
{
    /**
     * @param non-empty-string $uid
     * @param non-empty-string|null $email
     * @param non-empty-string|null $displayName
     * @param non-empty-string|null $phoneNumber
     * @param non-empty-string|null $photoUrl
     * @param list<UserInfo> $providerData
     * @param non-empty-string|null $passwordHash
     * @param non-empty-string|null $passwordSalt
     * @param array<int|non-empty-string, mixed> $customClaims
     * @param non-empty-string|null $tenantId
     */
    public function __construct(
        public string $uid,
        public ?string $email,
        public bool $emailVerified,
        public ?string $displayName,
        public ?string $phoneNumber,
        public ?string $photoUrl,
        public bool $disabled,
        public UserMetaData $metadata,
        public array $providerData,
        public ?MfaInfo $mfaInfo,
        public ?string $passwordHash,
        public ?string $passwordSalt,
        public array $customClaims,
        public ?string $tenantId,
        public ?DateTimeImmutable $tokensValidAfterTime,
    ) {
    }

    /**
     * @internal
     *
     * @param array<mixed> $data
     */
    public static function fromResponseData(array $data): self
    {
        $localId = $data['localId'] ?? null;

        if (!is_string($localId) || $localId === '') {
            throw new AuthError('Expected user record to contain a non-empty string "localId".');
        }

        $createdAt = $data['createdAt'] ?? null;

        if ((!is_string($createdAt) && !is_int($createdAt)) || (string) $createdAt === '') {
            throw new AuthError('Expected user record to contain a non-empty "createdAt" value.');
        }

        $validSince = array_key_exists('validSince', $data)
            ? DT::toUTCDateTimeImmutable($data['validSince'])
            : null;

        if (array_key_exists('customAttributes', $data)) {
            if (!is_string($data['customAttributes'])) {
                throw new AuthError('Expected customAttributes to be a JSON string.');
            }

            try {
                $decodedClaims = Json::decode($data['customAttributes'], false);
            } catch (UnexpectedValueException $e) {
                throw new AuthError('Unable to parse customAttributes: '.$e->getMessage(), previous: $e);
            }

            if (!($decodedClaims instanceof stdClass)) {
                throw new AuthError('Expected customAttributes to decode to a JSON object.');
            }

            $customClaims = Json::decode($data['customAttributes'], true);
        } else {
            $customClaims = [];
        }

        $firstMfaInfo = null;

        if (isset($data['mfaInfo'])) {
            if (!is_array($data['mfaInfo']) || !array_is_list($data['mfaInfo'])) {
                throw new AuthError('Expected user record field "mfaInfo" to be a list.');
            }

            if ($data['mfaInfo'] !== []) {
                if (!is_array($data['mfaInfo'][0])) {
                    throw new AuthError('Expected user record "mfaInfo" entry to be an array.');
                }

                /** @var MfaInfoResponseShape $firstMfaInfo */
                $firstMfaInfo = $data['mfaInfo'][0];
            }
        }

        /** @var UserRecordResponseShape $data */
        $providerUserInfo = array_map(UserInfo::fromResponseData(...), $data['providerUserInfo'] ?? []);

        return new self(
            $localId,
            $data['email'] ?? null,
            $data['emailVerified'] ?? false,
            $data['displayName'] ?? null,
            $data['phoneNumber'] ?? null,
            $data['photoUrl'] ?? null,
            $data['disabled'] ?? false,
            UserMetaData::fromResponseData($data),
            $providerUserInfo,
            $firstMfaInfo !== null ? MfaInfo::fromResponseData($firstMfaInfo) : null,
            $data['passwordHash'] ?? null,
            $data['salt'] ?? null,
            $customClaims,
            $data['tenantId'] ?? null,
            $validSince,
        );
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use DateInterval;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Query;
use Kreait\Firebase\Auth\CreateSessionCookie\FailedToCreateSessionCookie;
use Kreait\Firebase\Auth\MfaInfo;
use Kreait\Firebase\Auth\UserQuery;
use Kreait\Firebase\Auth\UserRecord;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\InvalidOobCode;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Kreait\Firebase\Exception\Auth\RevokedSessionCookie;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Request\CreateUser;
use Kreait\Firebase\Request\UpdateUser;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Kreait\Firebase\Util;
use Kreait\Firebase\Util\DT;
use Override;
use PHPUnit\Framework\Attributes\Group;

use function array_shift;
use function bin2hex;
use function iterator_to_array;
use function parse_str;
use function parse_url;
use function random_bytes;
use function random_int;
use function sleep;

use const PHP_URL_QUERY;

/**
 * @internal
 */
final class AuthTest extends IntegrationTestCase
{
    private static Auth $auth;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$auth = self::$factory->createAuth();
    }

    #[Group('emulator')]
    public function testUserLifecycle(): void
    {
        $uid = bin2hex(random_bytes(5));
        $email = self::randomEmail('lifecycle');
        $newEmail = self::randomEmail('lifecycle_new');
        $phone = '+1234567'.random_int(1000, 9999);
        $photoUrl = 'https://example.org/photo.jpg';

        $user = self::$auth->createUser(
            CreateUser::new()
                ->withUid($uid)
                ->withDisplayName('Initial Name')
                ->withPhotoUrl($photoUrl)
                ->withClearTextPassword('secret123')
                ->withPhoneNumber($phone)
                ->withUnverifiedEmail($email),
        );

        try {
            $this->assertSame($uid, $user->uid);
            $this->assertSame('Initial Name', $user->displayName);
            $this->assertSame($photoUrl, $user->photoUrl);
            $this->assertNotNull($user->passwordHash);
            $this->assertSame($phone, $user->phoneNumber);
            $this->assertSame($email, $user->email);
            $this->assertFalse($user->emailVerified);
            $this->assertFalse($user->disabled);

            // Lookups
            $this->assertSame($uid, self::$auth->getUserByEmail($email)->uid);
            $this->assertSame($uid, self::$auth->getUserByPhoneNumber($phone)->uid);

            $batch = self::$auth->getUsers([$uid, 'non_existing']);
            $this->assertInstanceOf(UserRecord::class, $batch[$uid]);
            $this->assertNull($batch['non_existing']);

            // Combined attribute update: verify email, remove photo/displayName, disable, change password
            $updated = self::$auth->updateUser(
                $uid,
                UpdateUser::new()
                    ->markEmailAsVerified()
                    ->withRemovedPhotoUrl()
                    ->withRemovedDisplayName()
                    ->markAsDisabled()
                    ->withClearTextPassword('new-secret-123'),
            );
            $this->assertTrue($updated->emailVerified);
            $this->assertNull($updated->photoUrl);
            $this->assertNull($updated->displayName);
            $this->assertTrue($updated->disabled);
            $this->assertInstanceOf(DateTimeImmutable::class, $updated->metadata->passwordUpdatedAt);

            // Enable, unlink phone, change & remove email, custom claims
            $this->assertFalse(self::$auth->enableUser($uid)->disabled);
            $this->assertNull(self::$auth->unlinkProvider($uid, 'phone')->phoneNumber);
            $this->assertSame($newEmail, self::$auth->changeUserEmail($uid, $newEmail)->email);

            $claims = ['admin' => true, 'groupId' => '1234'];
            self::$auth->setCustomUserClaims($uid, $claims);

            $withoutEmail = self::$auth->updateUser($uid, ['deleteEmail' => true, 'emailVerified' => false]);
            $this->assertNull($withoutEmail->email);
            $this->assertFalse($withoutEmail->emailVerified);
            $this->assertEqualsCanonicalizing($claims, $withoutEmail->customClaims);

            self::$auth->setCustomUserClaims($uid, null);
            $this->assertSame([], self::$auth->getUser($uid)->customClaims);
        } finally {
            self::$auth->deleteUser($uid);
        }

        try {
            self::$auth->getUser($uid);
            $this->fail('Expected UserNotFound on getUser.');
        } catch (UserNotFound) {
            // Expected
        }

        $this->expectException(UserNotFound::class);
        self::$auth->deleteUser($uid);
    }

    #[Group('emulator')]
    public function testSignInTokensAndSessionCookies(): void
    {
        $anon = self::$auth->signInAnonymously();
        $uid = $anon->firebaseUserId();
        $idToken = $anon->idToken();
        $this->assertIsString($uid);
        $this->assertIsString($idToken);
        $this->assertNull($anon->accessToken());
        $this->assertIsString($anon->refreshToken());

        try {
            // Verify ID token (string & parsed Token)
            $parsedToken = self::$auth->parseToken($idToken);
            $this->assertSame($uid, self::$auth->verifyIdToken($idToken)->claims()->get('sub'));
            $this->assertSame($uid, self::$auth->verifyIdToken($parsedToken)->claims()->get('sub'));

            // Session cookie create & verify
            $sessionCookie = self::$auth->createSessionCookie($idToken, new DateInterval('PT5M'));
            $this->assertSame($uid, self::$auth->parseToken($sessionCookie)->claims()->get('sub'));
            $this->assertSame($uid, self::$auth->verifySessionCookie($sessionCookie)->claims()->get('sub'));

            // Custom token (with claims) via signInAsUser + refresh token sign-in
            $asUser = self::$auth->signInAsUser($uid, ['role' => 'tester']);
            $this->assertSame($uid, $asUser->firebaseUserId());
            $this->assertIsString($asUser->idToken());
            $this->assertIsString($asUser->refreshToken());
            $this->assertSame('tester', self::$auth->verifyIdToken($asUser->idToken())->claims()->get('role'));

            $refreshed = self::$auth->signInWithRefreshToken($asUser->refreshToken());
            $this->assertIsString($refreshed->idToken());
            $this->assertIsString($refreshed->accessToken());
            $this->assertIsString($refreshed->refreshToken());
            $this->assertSame($uid, $refreshed->firebaseUserId());

            // Single sleep(1) to verify revocation for BOTH ID token and session cookie
            sleep(1);
            self::$auth->revokeRefreshTokens($uid);

            try {
                self::$auth->verifyIdToken($idToken, true);
                $this->fail('Expected RevokedIdToken.');
            } catch (RevokedIdToken) {
                // Expected
            }

            try {
                self::$auth->verifySessionCookie($sessionCookie, true);
                $this->fail('Expected RevokedSessionCookie.');
            } catch (RevokedSessionCookie) {
                // Expected
            }
        } finally {
            self::$auth->deleteUser($uid);
        }

        $this->expectException(FailedToCreateSessionCookie::class);
        $this->expectExceptionMessageMatches('/INVALID_ID_TOKEN/');
        self::$auth->createSessionCookie('invalid', 3600);
    }

    #[Group('emulator')]
    public function testEmailActionLinksAndPasswordReset(): void
    {
        $email = self::randomEmail('actions');
        $sendEmail = self::randomEmail('actions_send');
        $uidsToDelete = [];

        try {
            $user = self::$auth->createUserWithEmailAndPassword($email, 'old password');
            $uidsToDelete[] = $user->uid;

            // Separate user for send* to avoid Firebase per-user sendOobCode rate limiting
            $sendUser = self::$auth->createUserWithEmailAndPassword($sendEmail, 'old password');
            $uidsToDelete[] = $sendUser->uid;

            // Email/password sign-in
            $this->assertSame($user->uid, self::$auth->signInWithEmailAndPassword($email, 'old password')->firebaseUserId());

            // Email verification link (localized) & send (exercises verify_email ID token exchange)
            $verifyLink = self::$auth->getEmailVerificationLink($email, null, 'fr');
            $this->assertMatchesRegularExpression('~^https?://.+/action\?mode=verifyemail~i', $verifyLink);
            if (Util::authEmulatorHost() !== null) {
                $this->assertStringNotContainsString('lang=fr', $verifyLink);
            } else {
                $this->assertStringContainsString('lang=fr', $verifyLink);
            }
            self::$auth->sendEmailVerificationLink($sendEmail);

            // Sign-in with email link & oobCode
            $signInLink = self::$auth->getSignInWithEmailLink($email);
            $this->assertMatchesRegularExpression('~^https?://.+/action\?mode=signin~i', $signInLink);
            $signInOob = Query::parse((string) parse_url($signInLink, PHP_URL_QUERY))['oobCode'] ?? '';
            $this->assertSame($user->uid, self::$auth->signInWithEmailAndOobCode($email, $signInOob)->firebaseUserId());

            // Password reset link, verify code, confirm reset (and invalidate sessions)
            $resetLink = self::$auth->getPasswordResetLink($email);
            $this->assertMatchesRegularExpression('~^https?://.+/action\?mode=resetpassword~i', $resetLink);
            parse_str((string) parse_url($resetLink, PHP_URL_QUERY), $resetQuery);
            $resetOob = $resetQuery['oobCode'] ?? null;
            $this->assertIsString($resetOob);

            $this->assertSame($email, self::$auth->verifyPasswordResetCode($resetOob));
            $this->assertSame($email, self::$auth->confirmPasswordReset($resetOob, 'newPassword123'));
            $this->assertSame($user->uid, self::$auth->signInWithEmailAndPassword($email, 'newPassword123')->firebaseUserId());
        } finally {
            if ($uidsToDelete !== []) {
                self::$auth->deleteUsers($uidsToDelete, true);
            }
        }

        $this->expectException(InvalidOobCode::class);
        self::$auth->verifyPasswordResetCode('invalid');
    }

    #[Group('emulator')]
    public function testListAndBatchDeleteUsers(): void
    {
        $uidsToDelete = [];

        try {
            $enabled = self::$auth->createAnonymousUser();
            $uidsToDelete[] = $enabled->uid;

            $disabled = self::$auth->createAnonymousUser();
            $uidsToDelete[] = $disabled->uid;
            self::$auth->disableUser($disabled->uid);

            // listUsers with pagination across multiple pages (batchSize < maxResults)
            $this->assertCount(2, iterator_to_array(self::$auth->listUsers(2, 1)));

            // Non-forced batch delete only deletes disabled users
            $nonForced = self::$auth->deleteUsers([$enabled->uid, $disabled->uid]);
            $this->assertSame(1, $nonForced->successCount());
            $this->assertSame(1, $nonForced->failureCount());
            $this->assertCount(1, $nonForced->rawErrors());
            $uidsToDelete = [$enabled->uid];

            // Force delete cleans up remaining enabled user
            $forced = self::$auth->deleteUsers([$enabled->uid], true);
            $this->assertSame(1, $forced->successCount());
            $this->assertSame(0, $forced->failureCount());
            $this->assertSame([], $forced->rawErrors());
            $uidsToDelete = [];
        } finally {
            if ($uidsToDelete !== []) {
                self::$auth->deleteUsers($uidsToDelete, true);
            }
        }
    }

    public function testQueryUsersAndMultiFactor(): void
    {
        $uidsToDelete = [];
        $factor = [
            'mfaEnrollmentId' => '85dc3f7b-7bef-45b9-b9e6-0a1c2c656fed',
            'phoneInfo' => '+31123456789',
            'displayName' => '',
            'enrolledAt' => '2025-02-28T15:30:00Z',
        ];

        try {
            $first = self::$auth->createUser(
                CreateUser::new()
                    ->withVerifiedEmail(self::randomEmail('query_mfa'))
                    ->withPhoneNumber('+49'.random_int(90_000_000_000, 99_999_999_999)),
            );
            $uidsToDelete[] = $first->uid;

            $second = self::$auth->createAnonymousUser();
            $uidsToDelete[] = $second->uid;

            // Ordering & limit
            $asc = self::$auth->queryUsers(UserQuery::all()->withLimit(2)->sortedBy(UserQuery::FIELD_CREATED_AT)->inAscendingOrder());
            $a1 = array_shift($asc);
            $a2 = array_shift($asc);
            $this->assertInstanceOf(UserRecord::class, $a1);
            $this->assertInstanceOf(UserRecord::class, $a2);
            $this->assertGreaterThanOrEqual($a1->metadata->createdAt->getTimestamp(), $a2->metadata->createdAt->getTimestamp());

            $desc = self::$auth->queryUsers(UserQuery::all()->withLimit(2)->sortedBy(UserQuery::FIELD_CREATED_AT)->inDescendingOrder());
            $d1 = array_shift($desc);
            $d2 = array_shift($desc);
            $this->assertInstanceOf(UserRecord::class, $d1);
            $this->assertInstanceOf(UserRecord::class, $d2);
            $this->assertLessThanOrEqual($d1->metadata->createdAt->getTimestamp(), $d2->metadata->createdAt->getTimestamp());

            // Filters
            $byUid = self::$auth->queryUsers(['filter' => ['userId' => $first->uid]]);
            $this->assertCount(1, $byUid);
            $this->assertSame($first->uid, $byUid[$first->uid]->uid);

            $byEmail = self::$auth->queryUsers(['filter' => ['email' => $first->email]]);
            $this->assertCount(1, $byEmail);
            $this->assertSame($first->email, $byEmail[$first->uid]->email);

            $byPhone = self::$auth->queryUsers(['filter' => ['phoneNumber' => $first->phoneNumber]]);
            $this->assertCount(1, $byPhone);
            $this->assertSame($first->phoneNumber, $byPhone[$first->uid]->phoneNumber);

            // Multi-factor enrollment & reset (live-only)
            $enrolled = self::$auth->updateUser($first->uid, ['multifactors' => [$factor]]);
            $this->assertInstanceOf(MfaInfo::class, $enrolled->mfaInfo);
            $this->assertSame($factor['mfaEnrollmentId'], $enrolled->mfaInfo->mfaEnrollmentId);
            $this->assertSame($factor['phoneInfo'], $enrolled->mfaInfo->phoneInfo);
            $this->assertSame($factor['displayName'], $enrolled->mfaInfo->displayName);
            $this->assertEquals(DT::toUTCDateTimeImmutable($factor['enrolledAt']), $enrolled->mfaInfo->enrolledAt);

            $reset = self::$auth->updateUser($first->uid, ['resetmultifactor' => true]);
            $this->assertNull($reset->mfaInfo);
        } finally {
            if ($uidsToDelete !== []) {
                self::$auth->deleteUsers($uidsToDelete, true);
            }
        }
    }
}

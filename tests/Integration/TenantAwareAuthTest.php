<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Override;
use PHPUnit\Framework\Attributes\Group;

use function is_string;

/**
 * @internal
 */
#[Group('emulator')]
final class TenantAwareAuthTest extends IntegrationTestCase
{
    private static Auth $auth;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$tenantId === null) {
            self::markTestSkipped('Tenant aware tests require a tenant ID');
        }

        self::$auth = self::$factory
            ->withTenantId(self::$tenantId)
            ->createAuth();
    }

    public function testTenantScopedLifecycle(): void
    {
        $email = self::randomEmail('tenant');
        $user = self::$auth->createUserWithEmailAndPassword($email, 'password123');
        $uidsToDelete = [$user->uid];

        try {
            $this->assertSame(self::$tenantId, $user->tenantId);

            // Custom token carries tenant_id and signs in within the tenant
            $customToken = self::$auth->createCustomToken($user->uid);
            $this->assertSame(self::$tenantId, self::$auth->parseToken($customToken->toString())->claims()->get('tenant_id'));

            $signIn = self::$auth->signInWithCustomToken($customToken);
            $this->assertSame(self::$tenantId, $signIn->firebaseTenantId());

            $idToken = $signIn->idToken();
            $this->assertIsString($idToken);
            $this->assertSame($user->uid, self::$auth->verifyIdToken($idToken)->claims()->get('sub'));

            // Session cookie & action link scoped to tenant
            $sessionCookie = self::$auth->createSessionCookie($idToken, 300);
            $this->assertSame($user->uid, self::$auth->verifySessionCookie($sessionCookie)->claims()->get('sub'));

            $link = self::$auth->getEmailVerificationLink($email);
            $this->assertMatchesRegularExpression('~^https?://.+/action\?mode=verifyemail~i', $link);

            // Anonymous sign-in in tenant
            $anon = self::$auth->signInAnonymously();
            $this->assertSame(self::$tenantId, $anon->firebaseTenantId());
            if (is_string($anon->firebaseUserId())) {
                $uidsToDelete[] = $anon->firebaseUserId();
            }
        } finally {
            self::$auth->deleteUsers($uidsToDelete, true);
        }
    }
}

<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Util;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function random_bytes;
use function random_int;

/**
 * @internal
 */
#[Group('emulator')]
final class AuthEmulatorTest extends TestCase
{
    private Auth $auth;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (Util::authEmulatorHost() === null) {
            self::markTestSkipped('The Auth emulator must be running');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Util::rmenv('GOOGLE_APPLICATION_CREDENTIALS');
        $this->auth = (new Factory())->withProjectId('demo-firebase-php')->createAuth();
    }

    #[Test]
    #[RunInSeparateProcess]
    public function itWorksWithoutCredentials(): void
    {
        $email = bin2hex(random_bytes(5)).'@example.com';
        $phone = '+1234567'.random_int(1000, 9999);
        $user = $this->auth->createUser([
            'email' => $email,
            'clearTextPassword' => 'password123',
            'phoneNumber' => $phone,
        ]);

        try {
            $result = $this->auth->signInWithEmailAndPassword($email, 'password123');
            $this->assertSame($user->uid, $result->firebaseUserId());

            $token = $this->auth->verifyIdToken($result->idToken());
            $this->assertSame($user->uid, $token->claims()->get('sub'));

            // Provider UID lookup is only supported on the Auth emulator
            $this->assertSame($user->uid, $this->auth->getUserByProviderUid('phone', $phone)->uid);

            $this->expectException(UserNotFound::class);
            $this->auth->getUserByProviderUid('phone', '+192837465');
        } finally {
            $this->auth->deleteUser($user->uid);
        }
    }
}

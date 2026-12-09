<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Kreait\Firebase\AppCheck\DebugToken;
use Kreait\Firebase\Contract\AppCheck;
use Kreait\Firebase\Contract\AppCheckWithDebugTokens;
use Kreait\Firebase\Contract\AppCheckWithReplayProtection;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Override;

use function array_map;

/**
 * @internal
 */
final class AppCheckTest extends IntegrationTestCase
{
    private static AppCheck&AppCheckWithReplayProtection&AppCheckWithDebugTokens $appCheck;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        if (self::$appId === null) {
            self::markTestSkipped('AppCheck tests require an App ID');
        }

        self::$appCheck = self::$factory->createAppCheck();
    }

    public function testCreateAndVerifyTokens(): void
    {
        $this->assertNotNull(self::$appId);

        $defaultToken = self::$appCheck->createToken(self::$appId);
        $this->assertSame('3600s', $defaultToken->ttl);

        $verified = self::$appCheck->verifyToken($defaultToken->token);
        $this->assertSame(self::$appId, $verified->appId);
        $this->assertSame(self::$appId, $verified->token->app_id);

        $firstReplay = self::$appCheck->verifyTokenWithReplayProtection($defaultToken->token);
        $secondReplay = self::$appCheck->verifyTokenWithReplayProtection($defaultToken->token);

        // Replay-consumption state may not be visible immediately.
        $this->assertEventually(function () use ($defaultToken, &$secondReplay): bool {
            if ($secondReplay->alreadyConsumed === true) {
                return true;
            }

            $secondReplay = self::$appCheck->verifyTokenWithReplayProtection($defaultToken->token);

            return $secondReplay->alreadyConsumed === true;
        }, 3, 'Replay-consumption state did not become visible within 3 seconds.');

        $this->assertSame(self::$appId, $firstReplay->appId);
        $this->assertFalse($firstReplay->alreadyConsumed);
        $this->assertTrue($secondReplay->alreadyConsumed);

        $customToken = self::$appCheck->createToken(self::$appId, ['ttl' => 1800]);
        $this->assertSame('1800s', $customToken->ttl);
    }

    public function testDebugTokenLifecycle(): void
    {
        $this->assertNotNull(self::$appId);

        $debugToken = self::$appCheck->createDebugToken(self::$appId, 'Integration Test');

        try {
            $this->assertNotNull($debugToken->token);
            $this->assertSame('Integration Test', $debugToken->displayName);

            $fetched = self::$appCheck->getDebugToken(self::$appId, $debugToken->id);
            $this->assertSame($debugToken->name, $fetched->name);
            $this->assertNull($fetched->token);

            $names = array_map(static fn(DebugToken $token): string => $token->name, self::$appCheck->listDebugTokens(self::$appId));
            $this->assertContains($debugToken->name, $names);

            $updated = self::$appCheck->updateDebugToken(self::$appId, $debugToken->id, 'Integration Test (renamed)');
            $this->assertSame('Integration Test (renamed)', $updated->displayName);
        } finally {
            self::$appCheck->deleteDebugToken(self::$appId, $debugToken->id);
        }
    }
}

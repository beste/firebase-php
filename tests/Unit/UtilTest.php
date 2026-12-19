<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Iterator;
use Kreait\Firebase\Util;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function putenv;

/**
 * @internal
 */
final class UtilTest extends TestCase
{
    private ?string $previousAuthEmulatorHost = null;

    protected function setUp(): void
    {
        $this->previousAuthEmulatorHost = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
    }

    protected function tearDown(): void
    {
        if ($this->previousAuthEmulatorHost !== null) {
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $this->previousAuthEmulatorHost);
        } else {
            Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
        }
    }

    public function testUnsetAuthEmulatorHostReturnsNull(): void
    {
        $this->assertNull(Util::authEmulatorHost());
    }

    #[DataProvider('validAuthEmulatorHosts')]
    public function testValidAuthEmulatorHostsAreReturned(string $rawValue, string $expected): void
    {
        $this->setAuthEmulatorHost($rawValue);

        $this->assertSame($expected, Util::authEmulatorHost());
    }

    #[DataProvider('disabledAndMalformedAuthEmulatorHosts')]
    public function testDisabledAndMalformedAuthEmulatorHostsFailClosed(string $rawValue): void
    {
        $this->setAuthEmulatorHost($rawValue);

        $this->assertNull(Util::authEmulatorHost());
    }

    /**
     * @return Iterator<string, array{0: string, 1: string}>
     */
    public static function validAuthEmulatorHosts(): Iterator
    {
        yield 'localhost with port' => ['localhost:9099', 'localhost:9099'];
        yield 'trimmed whitespace' => ['  localhost:9099  ', 'localhost:9099'];
        yield 'docker underscore hostname' => ['firebase_emulator:9099', 'firebase_emulator:9099'];
        yield 'ipv4 with port' => ['127.0.0.1:9099', '127.0.0.1:9099'];
        yield 'bracketed ipv6 with port' => ['[::1]:9099', '[::1]:9099'];
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function disabledAndMalformedAuthEmulatorHosts(): Iterator
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'zero sentinel' => ['0'];
        yield 'false sentinel' => ['FALSE'];
        yield 'off sentinel' => ['off'];
        yield 'disabled sentinel' => ['disabled'];
        yield 'scheme' => ['http://localhost:9099'];
        yield 'userinfo' => ['user@localhost:9099'];
        yield 'path' => ['localhost:9099/path'];
        yield 'invalid port' => ['localhost:0'];
        yield 'leading zero ipv4' => ['01.0.0.1'];
        yield 'unbracketed ipv6' => ['::1'];
        yield 'newline' => ["localhost:9099\nfoo"];
    }

    private function setAuthEmulatorHost(string $value): void
    {
        $_ENV['FIREBASE_AUTH_EMULATOR_HOST'] = $value;
        $_SERVER['FIREBASE_AUTH_EMULATOR_HOST'] = $value;
        putenv('FIREBASE_AUTH_EMULATOR_HOST='.$value);
    }
}

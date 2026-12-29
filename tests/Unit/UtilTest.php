<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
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

    private ?string $previousRtdbEmulatorHost = null;

    protected function setUp(): void
    {
        $this->previousAuthEmulatorHost = Util::getenv('FIREBASE_AUTH_EMULATOR_HOST');
        $this->previousRtdbEmulatorHost = Util::getenv('FIREBASE_DATABASE_EMULATOR_HOST');
        Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
        Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
    }

    protected function tearDown(): void
    {
        if ($this->previousAuthEmulatorHost !== null) {
            Util::putenv('FIREBASE_AUTH_EMULATOR_HOST', $this->previousAuthEmulatorHost);
        } else {
            Util::rmenv('FIREBASE_AUTH_EMULATOR_HOST');
        }

        if ($this->previousRtdbEmulatorHost !== null) {
            Util::putenv('FIREBASE_DATABASE_EMULATOR_HOST', $this->previousRtdbEmulatorHost);
        } else {
            Util::rmenv('FIREBASE_DATABASE_EMULATOR_HOST');
        }
    }

    public function testUnsetAuthEmulatorHostReturnsNull(): void
    {
        $this->assertNull(Util::authEmulatorHost());
    }

    #[DataProvider('validAuthEmulatorHosts')]
    public function testValidAuthEmulatorHostsAreReturned(string $rawValue, string $expected): void
    {
        $this->setEnvVar('FIREBASE_AUTH_EMULATOR_HOST', $rawValue);

        $this->assertSame($expected, Util::authEmulatorHost());
    }

    #[DataProvider('disabledAuthEmulatorHosts')]
    public function testDisabledAuthEmulatorHostsReturnNull(string $rawValue): void
    {
        $this->setEnvVar('FIREBASE_AUTH_EMULATOR_HOST', $rawValue);

        $this->assertNull(Util::authEmulatorHost());
    }

    #[DataProvider('malformedAuthEmulatorHosts')]
    public function testMalformedAuthEmulatorHostsThrow(string $rawValue): void
    {
        $this->setEnvVar('FIREBASE_AUTH_EMULATOR_HOST', $rawValue);

        try {
            Util::authEmulatorHost();
            $this->fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString($rawValue, $e->getMessage());
        }
    }

    public function testUnsetRtdbEmulatorHostReturnsNull(): void
    {
        $this->assertNull(Util::rtdbEmulatorHost());
    }

    #[DataProvider('validRtdbEmulatorHosts')]
    public function testValidRtdbEmulatorHostsAreReturned(string $rawValue, string $expected): void
    {
        $this->setEnvVar('FIREBASE_DATABASE_EMULATOR_HOST', $rawValue);

        $this->assertSame($expected, Util::rtdbEmulatorHost());
    }

    #[DataProvider('disabledRtdbEmulatorHosts')]
    public function testDisabledRtdbEmulatorHostsReturnNull(string $rawValue): void
    {
        $this->setEnvVar('FIREBASE_DATABASE_EMULATOR_HOST', $rawValue);

        $this->assertNull(Util::rtdbEmulatorHost());
    }

    #[DataProvider('malformedRtdbEmulatorHosts')]
    public function testMalformedRtdbEmulatorHostsThrow(string $rawValue): void
    {
        $this->setEnvVar('FIREBASE_DATABASE_EMULATOR_HOST', $rawValue);

        try {
            Util::rtdbEmulatorHost();
            $this->fail('Expected InvalidArgumentException to be thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString($rawValue, $e->getMessage());
        }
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
    public static function disabledAuthEmulatorHosts(): Iterator
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'zero sentinel' => ['0'];
        yield 'false sentinel' => ['FALSE'];
        yield 'off sentinel' => ['off'];
        yield 'no sentinel' => ['no'];
        yield 'null sentinel' => ['null'];
        yield 'none sentinel' => ['none'];
        yield 'disabled sentinel' => ['disabled'];
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function malformedAuthEmulatorHosts(): Iterator
    {
        yield 'scheme' => ['http://localhost:9099'];
        yield 'https scheme' => ['https://example.com:9099'];
        yield 'userinfo' => ['user@localhost:9099'];
        yield 'path' => ['localhost:9099/path'];
        yield 'invalid port' => ['localhost:0'];
        yield 'leading zero ipv4' => ['01.0.0.1'];
        yield 'leading zero ipv4-mapped ipv6' => ['[::ffff:01.0.0.1]:9099'];
        yield 'unbracketed ipv6' => ['::1'];
        yield 'newline' => ["localhost:9099\nfoo"];
    }

    /**
     * @return Iterator<string, array{0: string, 1: string}>
     */
    public static function validRtdbEmulatorHosts(): Iterator
    {
        yield 'localhost with port' => ['localhost:9000', 'localhost:9000'];
        yield 'trimmed whitespace' => ['  localhost:9000  ', 'localhost:9000'];
        yield 'docker underscore hostname' => ['firebase_emulator:9000', 'firebase_emulator:9000'];
        yield 'ipv4 with port' => ['127.0.0.1:9000', '127.0.0.1:9000'];
        yield 'bracketed ipv6 with port' => ['[::1]:9000', '[::1]:9000'];
        yield 'ipv4-mapped ipv6 with port' => ['[::ffff:127.0.0.1]:9000', '[::ffff:127.0.0.1]:9000'];
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function disabledRtdbEmulatorHosts(): Iterator
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'zero sentinel' => ['0'];
        yield 'false sentinel' => ['FALSE'];
        yield 'off sentinel' => ['off'];
        yield 'no sentinel' => ['no'];
        yield 'null sentinel' => ['null'];
        yield 'none sentinel' => ['none'];
        yield 'disabled sentinel' => ['disabled'];
    }

    /**
     * @return Iterator<string, array{0: string}>
     */
    public static function malformedRtdbEmulatorHosts(): Iterator
    {
        yield 'scheme' => ['http://localhost:9000'];
        yield 'https scheme' => ['https://example.com:9000'];
        yield 'userinfo' => ['user@localhost:9000'];
        yield 'path' => ['localhost:9000/path'];
        yield 'invalid port' => ['localhost:0'];
        yield 'leading zero ipv4' => ['01.0.0.1'];
        yield 'leading zero ipv4-mapped ipv6' => ['[::ffff:01.0.0.1]:9000'];
        yield 'unbracketed ipv6' => ['::1'];
        yield 'newline' => ["localhost:9000\nfoo"];
    }

    private function setEnvVar(string $name, string $value): void
    {
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        putenv($name.'='.$value);
    }
}

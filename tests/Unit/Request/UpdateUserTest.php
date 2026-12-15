<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Request;

use Beste\Json;
use Iterator;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Request\UpdateUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class UpdateUserTest extends TestCase
{
    /**
     * @param array<array<string|mixed>> $properties
     * @param array<array<string|mixed>> $expected
     */
    #[DataProvider('propertiesProvider')]
    public function testWithProperties(array $properties, array $expected): void
    {
        $request = UpdateUser::withProperties($properties);

        $this->assertEqualsCanonicalizing($expected, $request->jsonSerialize());
    }

    public function testWithMissingUid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        UpdateUser::withProperties([])->jsonSerialize();
    }

    public function testFluentMutatorsReturnNewInstances(): void
    {
        $base = UpdateUser::new()->withUid('some-uid');
        $steps = [
            $base->withRemovedPhotoUrl(),
            $base->withRemovedDisplayName(),
            $base->withRemovedEmail(),
            $base->withRemovedPhoneNumber(),
            $base->withRemovedProvider('google.com'),
            $base->withCustomAttributes(['admin' => true]),
            $base->resetMultiFactor(),
            $base->withMultiFactors([['displayName' => 'Phone', 'phoneInfo' => '+123456789']]),
        ];

        $this->assertEquals(['localId' => 'some-uid'], $base->jsonSerialize());
        foreach ($steps as $next) {
            $this->assertNotSame($base, $next);
            $this->assertNotEquals(['localId' => 'some-uid'], $next->jsonSerialize());
        }
    }

    /**
     * @return Iterator<array<array<int, array<string, mixed>>, mixed>>
     */
    public static function propertiesProvider(): Iterator
    {
        // All non-mentioned attributes are already tested through the CreateUserTest
        $given = ['uid' => 'some-uid'];
        $expected = ['localId' => 'some-uid'];
        yield 'deletephoto' => [
            $given + ['deletephoto' => true],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deletephotourl' => [
            $given + ['deletephotourl' => true],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'removephoto' => [
            $given + ['removephoto' => true],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'removephotourl' => [
            $given + ['removephotourl' => true],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deleteAttribute photo' => [
            $given + ['deleteAttribute' => 'photo'],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deleteAttribute photourl' => [
            $given + ['deleteAttribute' => 'photourl'],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deleteAttributes photo' => [
            $given + ['deleteAttributes' => ['photo']],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deleteAttributes photourl' => [
            $given + ['deleteAttributes' => ['photourl']],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'ignore invalid entries between valid deletions' => [
            $given + ['deleteAttributes' => ['photo', null, '', 'unknown', 'email']],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL, UpdateUser::EMAIL]],
        ];
        yield 'deleteDisplayName' => [
            $given + ['deleteDisplayName' => true],
            $expected + ['deleteAttribute' => [UpdateUser::DISPLAY_NAME]],
        ];
        yield 'removeDisplayName' => [
            $given + ['removeDisplayName' => true],
            $expected + ['deleteAttribute' => [UpdateUser::DISPLAY_NAME]],
        ];
        yield 'deleteAttribute email' => [
            $given + ['deleteAttribute' => 'email'],
            $expected + ['deleteAttribute' => [UpdateUser::EMAIL]],
        ];
        yield 'deleteEmail' => [
            $given + ['deleteEmail' => true],
            $expected + ['deleteAttribute' => [UpdateUser::EMAIL]],
        ];
        yield 'removeEmail' => [
            $given + ['removeEmail' => true],
            $expected + ['deleteAttribute' => [UpdateUser::EMAIL]],
        ];
        yield 'deletephone' => [
            $given + ['deletephone' => true],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'deletephonenumber' => [
            $given + ['deletephonenumber' => true],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'removephone' => [
            $given + ['removephone' => true],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'removephonenumber' => [
            $given + ['removephonenumber' => true],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'phone is null' => [
            $given + ['phone' => null],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'phonenumber is null' => [
            $given + ['phonenumber' => null],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'phonenumber is empty string' => [
            $given + ['phonenumber' => ''],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'deleteprovider phone' => [
            $given + ['deleteprovider' => 'phone'],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'deleteproviders phone, password' => [
            $given + ['deleteproviders' => ['phone', 'password']],
            $expected + ['deleteProvider' => ['phone', 'password']],
        ];
        yield 'deleteproviders generator' => [
            $given + ['deleteproviders' => (static function (): Iterator {
                yield 'google.com';
            })()],
            $expected + ['deleteProvider' => ['google.com']],
        ];
        yield 'removeprovider phone' => [
            $given + ['removeprovider' => 'phone'],
            $expected + ['deleteProvider' => ['phone']],
        ];
        yield 'removeproviders phone, password' => [
            $given + ['removeproviders' => ['phone', 'password']],
            $expected + ['deleteProvider' => ['phone', 'password']],
        ];
        yield 'deleteAttribute displayname' => [
            $given + ['deleteAttribute' => 'displayname'],
            $expected + ['deleteAttribute' => [UpdateUser::DISPLAY_NAME]],
        ];
        yield 'deleteAttribute uppercase DISPLAY_NAME' => [
            $given + ['deleteAttribute' => 'DISPLAY_NAME'],
            $expected + ['deleteAttribute' => [UpdateUser::DISPLAY_NAME]],
        ];
        yield 'duplicate deleteAttributes are deduplicated' => [
            $given + ['deleteAttributes' => ['photo', 'photourl']],
            $expected + ['deleteAttribute' => [UpdateUser::PHOTO_URL]],
        ];
        yield 'deleteAttributes displayname' => [
            $given + ['deleteAttributes' => ['displayname']],
            $expected + ['deleteAttribute' => [UpdateUser::DISPLAY_NAME]],
        ];
        yield 'emailVerified true' => [
            $given + ['emailVerified' => true],
            $expected + ['emailVerified' => true],
        ];
        yield 'emailVerified false' => [
            $given + ['emailVerified' => false],
            $expected + ['emailVerified' => false],
        ];
        yield 'emailVerified null' => [
            $given + ['emailVerified' => null],
            $expected,
        ];
        yield 'customClaims' => [
            $given + ['customClaims' => $claims = ['admin' => true, 'groupId' => '1234']],
            $expected + ['customAttributes' => Json::encode($claims)],
        ];
        yield 'customAttributes' => [
            $given + ['customAttributes' => $claims = ['admin' => true, 'groupId' => '2345']],
            $expected + ['customAttributes' => Json::encode($claims)],
        ];
        yield 'resetMultiFactor true' => [
            $given + ['resetMultiFactor' => true],
            $expected + ['mfa' => ['enrollments' => []]],
        ];
        yield 'resetMultiFactor false' => [
            $given + ['resetMultiFactor' => false],
            $expected,
        ];
        yield 'multiFactors' => [
            $given + ['multiFactors' => $enrollments = [['displayName' => 'Phone', 'phoneInfo' => '+123456789']]],
            $expected + ['mfa' => ['enrollments' => $enrollments]],
        ];
    }

    public function testZeroUidAndRepeatedDeletionsKeepTheirJsonTypes(): void
    {
        $request = UpdateUser::withProperties(['uid' => '0', 'deleteAttributes' => ['photo', 'photourl', 'email']]);

        $data = $request->jsonSerialize();
        $this->assertSame('0', $data['localId'] ?? null);
        $this->assertSame(['PHOTO_URL', 'EMAIL'], $data['deleteAttribute'] ?? null);
    }
}

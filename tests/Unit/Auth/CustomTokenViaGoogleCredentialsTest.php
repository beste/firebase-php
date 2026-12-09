<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Auth;

use DateTimeImmutable;
use Google\Auth\SignBlobInterface;
use Kreait\Firebase\Auth\CustomTokenViaGoogleCredentials;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\TestCase;

use function base64_encode;

/**
 * @internal
 */
final class CustomTokenViaGoogleCredentialsTest extends TestCase
{
    public function testItCreatesAndParsesCustomTokensWithClaimsAndTenant(): void
    {
        $signer = $this->createStub(SignBlobInterface::class);
        $signer->method('getClientName')->willReturn('service-account@demo-project.iam.gserviceaccount.com');
        $signer->method('signBlob')->willReturnCallback(static fn(string $data): string => base64_encode('sig-'.$data));

        $expiresAt = new DateTimeImmutable('+30 minutes');
        $generator = new CustomTokenViaGoogleCredentials($signer, 'demo-tenant');
        $token = $generator->createCustomToken('some-uid', ['role' => 'admin'], $expiresAt);

        $parsed = (new Parser(new JoseEncoder()))->parse($token->toString());

        $this->assertInstanceOf(UnencryptedToken::class, $parsed);
        $this->assertSame('some-uid', $parsed->claims()->get('uid'));
        $this->assertSame('demo-tenant', $parsed->claims()->get('tenant_id'));
        $this->assertSame(['role' => 'admin'], $parsed->claims()->get('claims'));
        $this->assertSame('service-account@demo-project.iam.gserviceaccount.com', $parsed->claims()->get('iss'));

        // Default expiration (+1 hour) when expiresAt is omitted
        $defaultToken = (new CustomTokenViaGoogleCredentials($signer))->createCustomToken('default-uid');
        $defaultParsed = (new Parser(new JoseEncoder()))->parse($defaultToken->toString());
        $this->assertInstanceOf(UnencryptedToken::class, $defaultParsed);
        $this->assertSame('default-uid', $defaultParsed->claims()->get('uid'));
        $this->assertFalse($defaultParsed->claims()->has('tenant_id'));
    }
}

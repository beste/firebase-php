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
use function explode;

/**
 * @internal
 */
final class CustomTokenViaGoogleCredentialsTest extends TestCase
{
    public function testItCreatesAndParsesCustomTokensWithClaimsAndTenant(): void
    {
        $signedPayloads = [];
        $signer = $this->createStub(SignBlobInterface::class);
        $signer->method('getClientName')->willReturn('service-account@demo-project.iam.gserviceaccount.com');
        $signer->method('signBlob')->willReturnCallback(static function (string $data) use (&$signedPayloads): string {
            $signedPayloads[] = $data;

            return base64_encode('sig-'.$data);
        });

        $expiresAt = new DateTimeImmutable('+30 minutes');
        $generator = new CustomTokenViaGoogleCredentials($signer, 'demo-tenant');
        $token = $generator->createCustomToken('some-uid', ['role' => 'admin'], $expiresAt);

        $tokenParts = explode('.', $token->toString());
        $this->assertCount(3, $tokenParts);
        $this->assertSame($tokenParts[0].'.'.$tokenParts[1], $signedPayloads[0]);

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

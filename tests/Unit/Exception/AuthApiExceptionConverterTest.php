<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Exception;

use Beste\Json;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\Auth\ApiConnectionFailed;
use Kreait\Firebase\Exception\Auth\AuthError;
use Kreait\Firebase\Exception\Auth\CredentialsMismatch;
use Kreait\Firebase\Exception\Auth\EmailExists;
use Kreait\Firebase\Exception\Auth\EmailNotFound;
use Kreait\Firebase\Exception\Auth\ExpiredOobCode;
use Kreait\Firebase\Exception\Auth\InvalidCustomToken;
use Kreait\Firebase\Exception\Auth\InvalidOobCode;
use Kreait\Firebase\Exception\Auth\InvalidPassword;
use Kreait\Firebase\Exception\Auth\MissingPassword;
use Kreait\Firebase\Exception\Auth\OperationNotAllowed;
use Kreait\Firebase\Exception\Auth\PhoneNumberExists;
use Kreait\Firebase\Exception\Auth\ProviderLinkFailed;
use Kreait\Firebase\Exception\Auth\UserDisabled;
use Kreait\Firebase\Exception\Auth\UserNotFound;
use Kreait\Firebase\Exception\Auth\WeakPassword;
use Kreait\Firebase\Exception\AuthApiExceptionConverter;
use Kreait\Firebase\Http\ErrorResponseParser;
use Kreait\Firebase\Tests\CreatesRequestExceptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * @internal
 */
final class AuthApiExceptionConverterTest extends TestCase
{
    use CreatesRequestExceptions;

    private AuthApiExceptionConverter $converter;

    protected function setUp(): void
    {
        $this->converter = new AuthApiExceptionConverter(new ErrorResponseParser());
    }

    public function testRequestFailureWithoutAResponseKeepsTheOriginalError(): void
    {
        $failure = new RequestException('Request failed', new Request('POST', 'https://example.com'));

        $error = $this->converter->convertException($failure);

        $this->assertInstanceOf(AuthError::class, $error);
        $this->assertSame('Request failed', $error->getMessage());
        $this->assertSame($failure, $error->getPrevious());
    }

    public function testItConvertsARequestExceptionThatDoesNotIncludeValidJson(): void
    {
        $requestException = self::createGuzzleRequestException(
            'Error without valid json',
            new Request('GET', 'https://example.com'),
            new Response(400, [], $responseBody = '{"what is this"'),
        );

        $convertedError = $this->converter->convertException($requestException);

        $this->assertInstanceOf(AuthError::class, $convertedError);
        $this->assertSame($responseBody, $convertedError->getMessage());
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testItConvertsAConnectException(): void
    {
        $connectException = new ConnectException(
            'curl error xx',
            $this->createStub(RequestInterface::class),
        );

        $this->assertInstanceOf(ApiConnectionFailed::class, $this->converter->convertException($connectException));
    }

    public function testItCanHandleUnknownExceptions(): void
    {
        $this->assertInstanceOf(AuthError::class, $this->converter->convertException(new RuntimeException()));
    }

    /**
     * @param class-string<object> $expectedClass
     */
    #[DataProvider('requestErrors')]
    public function testItConvertsRequestExceptionsBecause(string $identifier, string $expectedClass): void
    {
        $requestException = self::createGuzzleRequestException(
            'Firebase Error Test',
            new Request('GET', 'https://example.com'),
            new Response(400, [], Json::encode([
                'error' => [
                    'errors' => [
                        'domain' => 'global',
                        'reason' => 'invalid',
                        'message' => $identifier,
                    ],
                    'code' => 400,
                    'message' => 'Some error that might include the identifier "'.$identifier.'"',
                ],
            ])),
        );

        $convertedError = $this->converter->convertException($requestException);

        $this->assertInstanceOf($expectedClass, $convertedError);
    }

    /**
     * @return Iterator<array<array<int, mixed>, mixed>>
     */
    public static function requestErrors(): Iterator
    {
        yield 'credentials mismatch' => ['CREDENTIALS_MISMATCH', CredentialsMismatch::class];
        yield 'an email already exists' => ['EMAIL_EXISTS', EmailExists::class];
        yield 'an email was not found' => ['EMAIL_NOT_FOUND', EmailNotFound::class];
        yield 'a custom token is invalid' => ['INVALID_CUSTOM_TOKEN', InvalidCustomToken::class];
        yield 'a password is invalid' => ['INVALID_PASSWORD', InvalidPassword::class];
        yield 'a password is missing' => ['MISSING_PASSWORD', MissingPassword::class];
        yield 'an operation is not allowed' => ['OPERATION_NOT_ALLOWED', OperationNotAllowed::class];
        yield 'a user is disabled' => ['USER_DISABLED', UserDisabled::class];
        yield 'a user was not found' => ['USER_NOT_FOUND', UserNotFound::class];
        yield 'a password is too weak' => ['WEAK_PASSWORD', WeakPassword::class];
        yield 'a phone number already exists' => ['PHONE_NUMBER_EXISTS', PhoneNumberExists::class];
        yield 'an idp credential is invalid' => ['INVALID_IDP_RESPONSE', ProviderLinkFailed::class];
        yield 'an idp credential is already linked' => ['FEDERATED_USER_ID_ALREADY_LINKED', ProviderLinkFailed::class];
        yield 'an id token is invalid or expired' => ['INVALID_ID_TOKEN', ProviderLinkFailed::class];
        yield 'an oob code is expired' => ['EXPIRED_OOB_CODE', ExpiredOobCode::class];
        yield 'an oob code is invalid' => ['INVALID_OOB_CODE', InvalidOobCode::class];
    }
}

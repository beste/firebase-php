<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\Exception;

use Beste\Clock\FrozenClock;
use Beste\Json;
use DateTimeImmutable;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Iterator;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\MessagingError;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\SenderIdMismatch;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Exception\MessagingApiExceptionConverter;
use Kreait\Firebase\Tests\CreatesRequestExceptions;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Throwable;

use const DATE_ATOM;

/**
 * @internal
 */
final class MessagingApiExceptionConverterTest extends TestCase
{
    use CreatesRequestExceptions;

    private MessagingApiExceptionConverter $converter;

    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->clock = FrozenClock::fromUTC();
        $this->converter = new MessagingApiExceptionConverter($this->clock);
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

    /**
     * @param class-string<object> $expectedClass
     */
    #[DataProvider('exceptions')]
    public function testItConvertsExceptions(Throwable $e, string $expectedClass): void
    {
        $converted = $this->converter->convertException($e);

        $this->assertInstanceOf($expectedClass, $converted);
    }

    /**
     * @return Iterator<array<array<int, mixed>, mixed>>
     */
    public static function exceptions(): Iterator
    {
        yield 'connection error' => [new ConnectException('Connection Failed', new Request('GET', 'https://example.com')), ApiConnectionFailed::class];
        yield '400' => [self::createRequestException(400, 'Bad request'), InvalidMessage::class];
        yield '401' => [self::createRequestException(401, 'Unauthenticated'), AuthenticationError::class];
        yield '403' => [self::createRequestException(403, 'Unauthorized'), AuthenticationError::class];
        yield '404' => [self::createRequestException(404, 'Not Found'), NotFound::class];
        yield '429' => [self::createRequestException(429, 'Too Many Requests'), QuotaExceeded::class];
        yield '500' => [self::createRequestException(500, 'Server broken'), ServerError::class];
        yield '502' => [self::createRequestException(502, 'Bad Gateway'), ServerUnavailable::class];
        yield '503' => [self::createRequestException(503, 'Server unavailable'), ServerUnavailable::class];
        yield '418' => [self::createRequestException(418, 'Some tea'), MessagingError::class];
        yield 'runtime error' => [new RuntimeException('Something else'), MessagingError::class];
    }

    public static function createRequestException(int $code, string $identifier): RequestException
    {
        return self::createGuzzleRequestException(
            'Firebase Error Test',
            new Request('GET', 'https://example.com'),
            new Response($code, [], Json::encode([
                'error' => [
                    'errors' => [
                        'domain' => 'global',
                        'reason' => 'invalid',
                        'message' => $identifier,
                    ],
                    'code' => $code,
                    'message' => 'Some error that might include the identifier "'.$identifier.'"',
                ],
            ])),
        );
    }

    public function testItConvertsASenderIdMismatchResponseIdentifiedByItsErrorCode(): void
    {
        // Error shape as returned by the FCM HTTP v1 API
        // https://firebase.google.com/docs/reference/fcm/rest/v1/ErrorCode
        $response = new Response(403, [], Json::encode([
            'error' => [
                'code' => 403,
                'message' => 'The caller does not have permission',
                'status' => 'PERMISSION_DENIED',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                        'errorCode' => 'SENDER_ID_MISMATCH',
                    ],
                ],
            ],
        ]));

        $converted = $this->converter->convertResponse($response);

        $this->assertInstanceOf(SenderIdMismatch::class, $converted);
        $this->assertNotSame([], $converted->errors());
    }

    public function testItConvertsASenderIdMismatchResponseIdentifiedByItsMessage(): void
    {
        $response = new Response(403, [], Json::encode([
            'error' => [
                'code' => 403,
                'message' => 'SenderId mismatch',
                'status' => 'PERMISSION_DENIED',
            ],
        ]));

        $this->assertInstanceOf(SenderIdMismatch::class, $this->converter->convertResponse($response));
    }

    public function testItConvertsOtherForbiddenResponsesToAuthenticationErrors(): void
    {
        $response = new Response(403, [], Json::encode([
            'error' => [
                'code' => 403,
                'message' => 'The caller does not have permission',
                'status' => 'PERMISSION_DENIED',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                        'errorCode' => 'THIRD_PARTY_AUTH_ERROR',
                    ],
                ],
            ],
        ]));

        $this->assertInstanceOf(AuthenticationError::class, $this->converter->convertResponse($response));
    }

    public function testItUsesJsonMessageWithoutFallbackRetryAfterOnJsonBadGateway(): void
    {
        $response = new Response(
            502,
            ['Content-Type' => 'application/JSON; charset=utf-8'],
            Json::encode(['error' => ['message' => 'Upstream JSON error']]),
        );

        $converted = $this->converter->convertResponse($response);

        $this->assertInstanceOf(ServerUnavailable::class, $converted);
        $this->assertSame('Upstream JSON error', $converted->getMessage());
        $this->assertNotInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
    }

    public function testItPreservesZeroCodeOnFallbackMessagingError(): void
    {
        $response = new Response(504, [], Json::encode(['error' => ['message' => 'Gateway Timeout']]));

        $converted = $this->converter->convertResponse($response);

        $this->assertInstanceOf(MessagingError::class, $converted);
        $this->assertSame(0, $converted->getCode());
    }

    public function testItKnowsWhenToRetryAfterWithSeconds(): void
    {
        $response = new Response(429, ['Retry-After' => '60']);

        $converted = $this->converter->convertResponse($response);
        $expected = $this->clock->now()->modify('+60 seconds');

        $this->assertInstanceOf(QuotaExceeded::class, $converted);
        $this->assertInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
        $this->assertSame($expected->getTimestamp(), $converted->retryAfter()->getTimestamp());
    }

    public function testItUsesTheRetryAfterHeaderOfABadGatewayResponse(): void
    {
        $response = new Response(502, ['Retry-After' => '60']);

        $converted = $this->converter->convertResponse($response);
        $expected = $this->clock->now()->modify('+60 seconds');

        $this->assertInstanceOf(ServerUnavailable::class, $converted);
        $this->assertInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
        $this->assertSame($expected->getTimestamp(), $converted->retryAfter()->getTimestamp());
    }

    public function testItUsesAFallbackRetryAfterOfABadGatewayResponse(): void
    {
        $response = new Response(status: 502);

        $converted = $this->converter->convertResponse($response);
        $expected = $this->clock->now()->modify('+30 seconds');

        $this->assertInstanceOf(ServerUnavailable::class, $converted);
        $this->assertInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
        $this->assertSame($expected->getTimestamp(), $converted->retryAfter()->getTimestamp());
    }

    public function testItKnowsWhenToRetryAfterWithDateStrings(): void
    {
        $expected = $this->clock->now()->modify('+60 seconds');

        $response = new Response(503, ['Retry-After' => $expected->format(DATE_ATOM)]);

        $converted = $this->converter->convertResponse($response);

        $this->assertInstanceOf(ServerUnavailable::class, $converted);
        $this->assertInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
        $this->assertSame($expected->getTimestamp(), $converted->retryAfter()->getTimestamp());
    }

    public function testItDoesNotKnowWhenToRetryWhenItDoesNotHaveTo(): void
    {
        $response = new Response(503); // no Retry-After

        $converted = $this->converter->convertResponse($response);

        $this->assertInstanceOf(ServerUnavailable::class, $converted);
        $this->assertNotInstanceOf(DateTimeImmutable::class, $converted->retryAfter());
    }

    public function testItHandlesJsonScalarErrorBodies(): void
    {
        foreach (['null', '"bad request"', '123', 'false'] as $body) {
            $converted = $this->converter->convertResponse(new Response(400, [], $body));

            $this->assertInstanceOf(InvalidMessage::class, $converted);
            $this->assertSame($body, $converted->getMessage());
            $this->assertSame([], $converted->errors());
        }
    }

    public function testItPreservesTopLevelJsonErrorListsAndNulPrefixedErrorObjects(): void
    {
        $listBody = '[{"message":"one"}]';
        $convertedList = $this->converter->convertResponse(new Response(400, [], $listBody));
        $this->assertInstanceOf(InvalidMessage::class, $convertedList);
        $this->assertSame($listBody, $convertedList->getMessage());
        $this->assertSame([['message' => 'one']], $convertedList->errors());

        $nulBody = '{"\u0000k":1,"error":{"message":"Readable error"}}';
        $convertedNul = $this->converter->convertResponse(new Response(400, [], $nulBody));
        $this->assertInstanceOf(InvalidMessage::class, $convertedNul);
        $this->assertSame('Readable error', $convertedNul->getMessage());
    }

    public function testItIgnoresMalformedOrOverflowingNumericRetryAfterHeaders(): void
    {
        foreach (['1.5e9', '-10', '+60', '999999999999999999999999'] as $header) {
            $converted = $this->converter->convertResponse(new Response(429, ['Retry-After' => $header]));

            $this->assertInstanceOf(QuotaExceeded::class, $converted);
            $this->assertNull($converted->retryAfter());
        }
    }

    public function testItParsesZeroPaddedRetryAfterDelayHeaders(): void
    {
        $sixty = $this->converter->convertResponse(new Response(429, ['Retry-After' => '0060']));
        $this->assertInstanceOf(QuotaExceeded::class, $sixty);
        $this->assertSame(
            $this->clock->now()->modify('+60 seconds')->getTimestamp(),
            $sixty->retryAfter()?->getTimestamp(),
        );

        $zero = $this->converter->convertResponse(new Response(429, ['Retry-After' => '00']));
        $this->assertInstanceOf(QuotaExceeded::class, $zero);
        $this->assertSame(
            $this->clock->now()->getTimestamp(),
            $zero->retryAfter()?->getTimestamp(),
        );
    }

    public function testRetryAfterSurvivesWithErrorsInBothOrders(): void
    {
        $retryAfter = $this->clock->now()->modify('+45 seconds');

        foreach ([new QuotaExceeded('quota'), new ServerUnavailable('unavailable')] as $exception) {
            $afterErrors = $exception->withRetryAfter($retryAfter)->withErrors(['a' => 1]);
            $this->assertSame($retryAfter, $afterErrors->retryAfter());
            $this->assertSame(['a' => 1], $afterErrors->errors());

            $afterRetry = $exception->withErrors(['a' => 1])->withRetryAfter($retryAfter);
            $this->assertSame($retryAfter, $afterRetry->retryAfter());
            $this->assertSame(['a' => 1], $afterRetry->errors());
        }
    }
}

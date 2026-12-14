<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception;

use GuzzleHttp\Exception\RequestException;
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
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function stripos;

/**
 * @internal
 */
final readonly class AuthApiExceptionConverter
{
    /**
     * @var array<non-empty-string, array{0: class-string<AuthException>, 1: non-empty-string}>
     */
    private const array ERROR_MAP = [
        'credentials_mismatch' => [CredentialsMismatch::class, 'Invalid custom token: The custom token corresponds to a different Firebase project.'],
        'email_exists' => [EmailExists::class, 'The email address is already in use by another account.'],
        'email_not_found' => [EmailNotFound::class, 'There is no user record corresponding to this identifier. The user may have been deleted.'],
        'invalid_custom_token' => [InvalidCustomToken::class, 'Invalid custom token: The custom token format is incorrect or the token is invalid for some reason (e.g. expired, invalid signature, etc.)'],
        'invalid_password' => [InvalidPassword::class, 'The password is invalid or the user does not have a password.'],
        'missing_password' => [MissingPassword::class, 'Missing Password'],
        'operation_not_allowed' => [OperationNotAllowed::class, 'Operation not allowed.'],
        'user_disabled' => [UserDisabled::class, 'The user account has been disabled by an administrator.'],
        'user_not_found' => [UserNotFound::class, 'There is no user record corresponding to this identifier. The user may have been deleted.'],
        'weak_password' => [WeakPassword::class, 'The password must be 6 characters long or more.'],
        'phone_number_exists' => [PhoneNumberExists::class, 'The phone number is already in use by another account.'],
        'invalid_idp_response' => [ProviderLinkFailed::class, 'The supplied auth credential is malformed or has expired.'],
        'invalid_id_token' => [ProviderLinkFailed::class, "The user's credential is no longer valid. The user must sign in again."],
        'federated_user_id_already_linked' => [ProviderLinkFailed::class, 'This credential is already associated with a different user account.'],
        'expired_oob_code' => [ExpiredOobCode::class, 'The action code has expired.'],
        'invalid_oob_code' => [InvalidOobCode::class, 'The action code is invalid. This can happen if the code is malformed, expired, or has already been used.'],
    ];

    public function __construct(private ErrorResponseParser $responseParser)
    {
    }

    public function convertException(Throwable $exception): AuthException
    {
        if ($exception instanceof RequestException) {
            return $this->convertGuzzleRequestException($exception);
        }

        if ($exception instanceof NetworkExceptionInterface) {
            return new ApiConnectionFailed(
                message: 'Unable to connect to the API: '.$exception->getMessage(),
                previous: $exception
            );
        }

        return new AuthError(message: $exception->getMessage(), previous: $exception);
    }

    private function convertGuzzleRequestException(RequestException $e): AuthException
    {
        $message = $e->getMessage();
        $code = $e->getCode();
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;

        if ($response instanceof ResponseInterface) {
            $message = $this->responseParser->getErrorReasonFromResponse($response);
            $code = $response->getStatusCode();
        }

        foreach (self::ERROR_MAP as $needle => [$exceptionClass, $friendlyMessage]) {
            if (stripos($message, $needle) !== false) {
                return new $exceptionClass($friendlyMessage, $code, $e);
            }
        }

        return new AuthError($message, $code, $e);
    }
}

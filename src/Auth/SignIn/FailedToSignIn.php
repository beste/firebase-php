<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth\SignIn;

use Kreait\Firebase\Auth\SignIn;
use Kreait\Firebase\Exception\AuthException;
use Kreait\Firebase\Exception\RuntimeException;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class FailedToSignIn extends RuntimeException implements AuthException
{
    private ?SignIn $action = null;

    private ?ResponseInterface $response = null;

    public static function withActionAndResponse(SignIn $action, ResponseInterface $response): self
    {
        $message = ErrorResponseParser::extractErrorMessage($response, 'Failed to sign in');

        $error = new self($message);
        $error->action = $action;
        $error->response = $response;

        return $error;
    }

    public static function fromPrevious(Throwable $e): self
    {
        return new self(
            message: 'Sign in failed: '.$e->getMessage(),
            previous: $e
        );
    }

    public function action(): ?SignIn
    {
        return $this->action;
    }

    public function response(): ?ResponseInterface
    {
        return $this->response;
    }
}

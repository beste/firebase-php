<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth\SendActionLink;

use Kreait\Firebase\Auth\SendActionLink;
use Kreait\Firebase\Exception\AuthException;
use Kreait\Firebase\Exception\RuntimeException;
use Kreait\Firebase\Http\ErrorResponseParser;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

final class FailedToSendActionLink extends RuntimeException implements AuthException
{
    private ?SendActionLink $action = null;

    private ?ResponseInterface $response = null;

    public static function withActionAndResponse(#[SensitiveParameter] SendActionLink $action, ResponseInterface $response): self
    {
        $message = ErrorResponseParser::extractErrorMessage($response, 'Failed to send action link');

        $error = new self($message);
        $error->action = $action;
        $error->response = $response;

        return $error;
    }

    public function action(): ?SendActionLink
    {
        return $this->action;
    }

    public function response(): ?ResponseInterface
    {
        return $this->response;
    }
}

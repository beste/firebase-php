<?php

declare(strict_types=1);

namespace Kreait\Firebase\Exception\Messaging;

use DateTimeImmutable;
use Kreait\Firebase\Exception\HasErrors;
use Kreait\Firebase\Exception\MessagingException;
use Kreait\Firebase\Exception\RuntimeException;

final class ServerUnavailable extends RuntimeException implements MessagingException
{
    use HasErrors;

    private ?DateTimeImmutable $retryAfter = null;

    public function withRetryAfter(DateTimeImmutable $retryAfter): self
    {
        $new = new self(message: $this->getMessage(), previous: $this->getPrevious());
        $new->errors = $this->errors;
        $new->retryAfter = $retryAfter;

        return $new;
    }

    public function retryAfter(): ?DateTimeImmutable
    {
        return $this->retryAfter;
    }
}

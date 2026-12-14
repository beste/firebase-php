<?php

declare(strict_types=1);

namespace Kreait\Firebase\Request;

use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Value\ClearTextPassword;
use Kreait\Firebase\Value\Email;
use Kreait\Firebase\Value\Uid;
use Kreait\Firebase\Value\Url;

use SensitiveParameter;

use function array_filter;
use function preg_replace;
use function strtolower;

/**
 * @internal
 *
 * @template T
 */
trait EditUserTrait
{
    protected ?string $uid = null;

    protected ?string $email = null;

    protected ?string $displayName = null;

    protected ?bool $emailIsVerified = null;

    protected ?string $phoneNumber = null;

    protected ?string $photoUrl = null;

    protected ?bool $disableUser = null;

    protected ?string $clearTextPassword = null;

    /** @var array<string, mixed>|null */
    protected ?array $multiFactor = null;

    public function withUid(string $uid): self
    {
        $request = clone $this;
        $request->uid = Uid::fromString($uid)->value;

        return $request;
    }

    public function withEmail(string $email): self
    {
        $request = clone $this;
        $request->email = Email::fromString($email)->value;

        return $request;
    }

    public function withVerifiedEmail(string $email): self
    {
        $request = clone $this;
        $request->email = Email::fromString($email)->value;
        $request->emailIsVerified = true;

        return $request;
    }

    public function withUnverifiedEmail(string $email): self
    {
        $request = clone $this;
        $request->email = Email::fromString($email)->value;
        $request->emailIsVerified = false;

        return $request;
    }

    public function withDisplayName(string $displayName): self
    {
        $request = clone $this;
        $request->displayName = $displayName;

        return $request;
    }

    /**
     * @param non-empty-string|null $phoneNumber
     */
    public function withPhoneNumber(string|null $phoneNumber): self
    {
        $request = clone $this;
        $request->phoneNumber = $phoneNumber;

        return $request;
    }

    public function withPhotoUrl(string $url): self
    {
        $request = clone $this;
        $request->photoUrl = Url::fromString($url)->value;

        return $request;
    }

    public function markAsDisabled(): self
    {
        $request = clone $this;
        $request->disableUser = true;

        return $request;
    }

    public function markAsEnabled(): self
    {
        $request = clone $this;
        $request->disableUser = false;

        return $request;
    }

    public function markEmailAsVerified(): self
    {
        $request = clone $this;
        $request->emailIsVerified = true;

        return $request;
    }

    public function markEmailAsUnverified(): self
    {
        $request = clone $this;
        $request->emailIsVerified = false;

        return $request;
    }

    public function withClearTextPassword(#[SensitiveParameter] string $clearTextPassword): self
    {
        $request = clone $this;
        $request->clearTextPassword = ClearTextPassword::fromString($clearTextPassword)->value;

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    public function prepareJsonSerialize(): array
    {
        return array_filter([
            'localId' => $this->uid,
            'disableUser' => $this->disableUser,
            'displayName' => $this->displayName,
            'email' => $this->email,
            'emailVerified' => $this->emailIsVerified,
            'phoneNumber' => $this->phoneNumber,
            'photoUrl' => $this->photoUrl,
            'password' => $this->clearTextPassword,
            'mfa' => $this->multiFactor,
        ], static fn($value): bool => $value !== null);
    }

    public function hasUid(): bool
    {
        return (bool) $this->uid;
    }

    /**
     * @param T $request
     * @param array<string, mixed> $properties
     *
     * @throws InvalidArgumentException when invalid properties have been provided
     *
     * @return T
     */
    protected static function withEditableProperties(self $request, array $properties): self
    {
        foreach ($properties as $key => $value) {
            $request = match (strtolower((string) preg_replace('/[^a-z]/i', '', $key))) {
                'uid', 'localid' => $request->withUid($value),
                'email' => $request->withEmail($value),
                'unverifiedemail' => $request->withUnverifiedEmail($value),
                'verifiedemail' => $request->withVerifiedEmail($value),
                'emailverified' => match ($value) {
                    true => $request->markEmailAsVerified(),
                    false => $request->markEmailAsUnverified(),
                    default => $request,
                },
                'displayname' => $request->withDisplayName($value),
                'phone', 'phonenumber' => $request->withPhoneNumber($value),
                'photo', 'photourl' => $request->withPhotoUrl($value),
                'disableuser', 'disabled', 'isdisabled' => match ($value) {
                    true => $request->markAsDisabled(),
                    false => $request->markAsEnabled(),
                    default => $request,
                },
                'enableuser', 'enabled', 'isenabled' => match ($value) {
                    true => $request->markAsEnabled(),
                    false => $request->markAsDisabled(),
                    default => $request,
                },
                'password', 'cleartextpassword' => $request->withClearTextPassword($value),
                default => $request,
            };
        }

        return $request;
    }
}

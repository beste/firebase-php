<?php

declare(strict_types=1);

namespace Kreait\Firebase\Request;

use Beste\Json;
use JsonSerializable;
use Kreait\Firebase\Exception\InvalidArgumentException;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function preg_replace;
use function strtolower;

final class UpdateUser implements JsonSerializable
{
    /** @phpstan-use EditUserTrait<self> */
    use EditUserTrait;

    public const string DISPLAY_NAME = 'DISPLAY_NAME';

    public const string PHOTO_URL = 'PHOTO_URL';

    public const string EMAIL = 'EMAIL';

    /**
     * @var list<non-empty-string>
     */
    private array $attributesToDelete = [];

    /**
     * @var list<non-empty-string>
     */
    private array $providersToDelete = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $customAttributes = null;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $properties
     *
     * @throws InvalidArgumentException when invalid properties have been provided
     */
    public static function withProperties(array $properties): self
    {
        $request = self::withEditableProperties(new self(), $properties);

        foreach ($properties as $key => $value) {
            $normalizedKey = strtolower((string) preg_replace('/[^a-z]/i', '', $key));

            $request = match ($normalizedKey) {
                'deletephoto', 'deletephotourl', 'removephoto', 'removephotourl' => $request->withRemovedPhotoUrl(),
                'deletedisplayname', 'removedisplayname' => $request->withRemovedDisplayName(),
                'deleteemail', 'removeemail' => $request->withRemovedEmail(),
                'deleteattribute', 'deleteattributes' => self::applyDeletedAttributes($request, (array) $value),
                'customattributes', 'customclaims' => $request->withCustomAttributes($value),
                'phonenumber', 'phone' => in_array($value, [false, null, ''], true) ? $request->withRemovedPhoneNumber() : $request,
                'deletephone', 'deletephonenumber', 'removephone', 'removephonenumber' => $request->withRemovedPhoneNumber(),
                'deleteprovider', 'deleteproviders', 'removeprovider', 'removeproviders' => self::applyDeletedProviders($request, $value),
                'resetmultifactor' => $value === true ? $request->resetMultiFactor() : $request,
                'multifactors' => $request->withMultiFactors($value),
                default => $request,
            };
        }

        return $request;
    }

    /**
     * @param array<mixed> $attributes
     */
    private static function applyDeletedAttributes(self $request, array $attributes): self
    {
        foreach ($attributes as $attribute) {
            if (!is_string($attribute) || $attribute === '') {
                continue;
            }

            $request = match (strtolower((string) preg_replace('/[^a-z]/i', '', $attribute))) {
                'displayname' => $request->withRemovedDisplayName(),
                'photo', 'photourl' => $request->withRemovedPhotoUrl(),
                'email' => $request->withRemovedEmail(),
                default => $request,
            };
        }

        return $request;
    }

    /**
     * @param iterable<mixed>|string $providers
     */
    private static function applyDeletedProviders(self $request, iterable|string $providers): self
    {
        if (is_string($providers)) {
            $providers = [$providers];
        }

        foreach ($providers as $provider) {
            $request = $request->withRemovedProvider($provider);
        }

        return $request;
    }

    public function withRemovedPhoneNumber(): self
    {
        $request = clone $this;
        $request->phoneNumber = null;

        $request->providersToDelete[] = 'phone';

        return $request;
    }

    /**
     * @param non-empty-string $provider
     */
    public function withRemovedProvider(string $provider): self
    {
        $request = clone $this;
        $request->providersToDelete[] = $provider;

        return $request;
    }

    public function withRemovedDisplayName(): self
    {
        $request = clone $this;
        $request->displayName = null;
        $request->attributesToDelete[] = self::DISPLAY_NAME;

        return $request;
    }

    public function withRemovedPhotoUrl(): self
    {
        $request = clone $this;
        $request->photoUrl = null;
        $request->attributesToDelete[] = self::PHOTO_URL;

        return $request;
    }

    public function withRemovedEmail(): self
    {
        $request = clone $this;
        $request->email = null;
        $request->attributesToDelete[] = self::EMAIL;

        return $request;
    }

    /**
     * @param array<array-key, array{
     *     'mfaEnrollmentId'?: string,
     *     'displayName': string,
     *     'phoneInfo': string,
     *     'enrolledAt'?: string,
     * }> $enrollments
     */
    public function withMultiFactors(array $enrollments): self
    {
        $request = clone $this;
        $request->multiFactor ??= [];
        $request->multiFactor['enrollments'] = $enrollments;

        return $request;
    }

    public function resetMultiFactor(): self
    {
        $request = clone $this;
        $request->multiFactor ??= [];
        $request->multiFactor['enrollments'] = [];

        return $request;
    }

    /**
     * @param array<string, mixed> $customAttributes
     */
    public function withCustomAttributes(array $customAttributes): self
    {
        $request = clone $this;
        $request->customAttributes = $customAttributes;

        return $request;
    }

    /**
     * @return array{
     *     customAttributes?: string,
     *     deleteAttribute?: list<non-empty-string>,
     *     deleteProvider?: list<non-empty-string>,
     *     ...<string, mixed>
     * }
     */
    public function jsonSerialize(): array
    {
        if (!$this->hasUid()) {
            throw new InvalidArgumentException('A uid is required to update an existing user.');
        }

        $data = $this->prepareJsonSerialize();

        if (is_array($this->customAttributes)) {
            $data['customAttributes'] = Json::encode((object) $this->customAttributes);
        }

        if ($this->attributesToDelete !== []) {
            $data['deleteAttribute'] = array_values(array_unique($this->attributesToDelete));
        }

        if ($this->providersToDelete !== []) {
            $data['deleteProvider'] = $this->providersToDelete;
        }

        return $data;
    }
}

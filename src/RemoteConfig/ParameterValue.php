<?php

declare(strict_types=1);

namespace Kreait\Firebase\RemoteConfig;

use JsonSerializable;

use function array_key_exists;

/**
 * @phpstan-import-type RemoteConfigExperimentValueShape from ExperimentValue
 * @phpstan-import-type RemoteConfigPersonalizationValueShape from PersonalizationValue
 * @phpstan-import-type RemoteConfigRolloutValueShape from RolloutValue
 *
 * @phpstan-type RemoteConfigParameterValueShape array{
 *     value?: string,
 *     useInAppDefault?: bool,
 *     personalizationValue?: RemoteConfigPersonalizationValueShape,
 *     rolloutValue?: RemoteConfigRolloutValueShape,
 *     experimentValue?: RemoteConfigExperimentValueShape
 * }
 *
 * @see https://firebase.google.com/docs/reference/remote-config/rest/v1/RemoteConfig#remoteconfigparametervalue
 */
final readonly class ParameterValue implements JsonSerializable
{
    private function __construct(
        private ?string $value = null,
        private ?bool $useInAppDefault = null,
        private ?PersonalizationValue $personalizationValue = null,
        private ?RolloutValue $rolloutValue = null,
        private ?ExperimentValue $experimentValue = null,
    ) {
    }

    public static function withValue(string $value): self
    {
        return new self(value: $value);
    }

    public static function inAppDefault(): self
    {
        return new self(useInAppDefault: true);
    }

    public static function withPersonalizationValue(PersonalizationValue $value): self
    {
        return new self(personalizationValue: $value);
    }

    public static function withRolloutValue(RolloutValue $value): self
    {
        return new self(rolloutValue: $value);
    }

    public static function withExperimentValue(ExperimentValue $value): self
    {
        return new self(experimentValue: $value);
    }

    /**
     * @param RemoteConfigParameterValueShape $data
     */
    public static function fromArray(array $data): self
    {
        return match (true) {
            array_key_exists('value', $data) => self::withValue($data['value']),
            ($data['useInAppDefault'] ?? false) === true => self::inAppDefault(),
            array_key_exists('personalizationValue', $data) => self::withPersonalizationValue(PersonalizationValue::fromArray($data['personalizationValue'])),
            array_key_exists('rolloutValue', $data) => self::withRolloutValue(RolloutValue::fromArray($data['rolloutValue'])),
            array_key_exists('experimentValue', $data) => self::withExperimentValue(ExperimentValue::fromArray($data['experimentValue'])),
            default => new self(),
        };
    }

    /**
     * @return RemoteConfigParameterValueShape
     */
    public function toArray(): array
    {
        return match (true) {
            $this->value !== null => ['value' => $this->value],
            $this->useInAppDefault !== null => ['useInAppDefault' => $this->useInAppDefault],
            $this->personalizationValue instanceof PersonalizationValue => ['personalizationValue' => $this->personalizationValue->toArray()],
            $this->rolloutValue instanceof RolloutValue => ['rolloutValue' => $this->rolloutValue->toArray()],
            $this->experimentValue instanceof ExperimentValue => ['experimentValue' => $this->experimentValue->toArray()],
            default => [],
        };
    }

    /**
     * @return RemoteConfigParameterValueShape
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}

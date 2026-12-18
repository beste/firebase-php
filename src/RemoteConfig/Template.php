<?php

declare(strict_types=1);

namespace Kreait\Firebase\RemoteConfig;

use JsonSerializable;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\Exception\RemoteConfig\ValidationFailed;
use SensitiveParameter;

use function array_filter;
use function array_flip;
use function array_map;
use function array_unique;
use function array_values;
use function sprintf;

/**
 * @phpstan-import-type RemoteConfigConditionShape from Condition
 * @phpstan-import-type RemoteConfigParameterShape from Parameter
 * @phpstan-import-type RemoteConfigParameterGroupShape from ParameterGroup
 * @phpstan-import-type RemoteConfigVersionShape from Version
 *
 * @phpstan-type RemoteConfigTemplateShape array{
 *     conditions?: list<RemoteConfigConditionShape>|null,
 *     parameters?: array<int|non-empty-string, RemoteConfigParameterShape>|null,
 *     version?: RemoteConfigVersionShape,
 *     parameterGroups?: array<int|non-empty-string, RemoteConfigParameterGroupShape>|null
 * }
 *
 * @see https://firebase.google.com/docs/reference/remote-config/rest/v1/RemoteConfig
 */
class Template implements JsonSerializable
{
    private string $etag = '*';

    /**
     * @var array<int|non-empty-string, Parameter>
     */
    private array $parameters = [];

    /**
     * @var array<int|non-empty-string, ParameterGroup>
     */
    private array $parameterGroups = [];

    /**
     * @var list<Condition>
     */
    private array $conditions = [];

    private ?Version $version = null;

    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * @param RemoteConfigTemplateShape $data
     */
    public static function fromArray(#[SensitiveParameter] array $data, ?string $etag = null): self
    {
        return self::parse($data, $etag);
    }

    /**
     * @internal
     * @param self|RemoteConfigTemplateShape $value
     */
    public static function forRequest(#[SensitiveParameter] self|array $value): self
    {
        // Array imports already reject invalid top-level parameters with InvalidArgumentException.
        $template = $value instanceof self ? $value : self::parse($value);

        try {
            if ($value instanceof self) {
                $template->checkParameterConditions();
            }

            $template->checkGroupConditions();
        } catch (InvalidArgumentException $e) {
            throw new ValidationFailed($e->getMessage(), previous: $e);
        }

        return $template;
    }

    /** @param RemoteConfigTemplateShape $data */
    private static function parse(#[SensitiveParameter] array $data, ?string $etag = null): self
    {
        $template = new self();
        $template->etag = $etag ?? '*';

        foreach ($data['conditions'] ?? [] as $conditionData) {
            $template->conditions[] = Condition::fromArray($conditionData);
        }

        foreach ($data['parameters'] ?? [] as $name => $parameterData) {
            $name = (string) $name;
            $template->parameters[$name] = self::buildParameter($name, $parameterData);
        }
        $template->checkParameterConditions();

        foreach ($data['parameterGroups'] ?? [] as $name => $parameterGroupData) {
            $name = (string) $name;
            $template->parameterGroups[$name] = self::buildParameterGroup($name, $parameterGroupData);
        }

        if (isset($data['version'])) {
            $template->version = Version::fromArray($data['version']);
        }

        return $template;
    }

    public function etag(): string
    {
        return $this->etag;
    }

    /**
     * @return Condition[]
     */
    public function conditions(): array
    {
        return $this->conditions;
    }

    /**
     * @return array<int|non-empty-string, Parameter>
     */
    public function parameters(): array
    {
        return $this->parameters;
    }

    /**
     * @return array<int|non-empty-string, ParameterGroup>
     */
    public function parameterGroups(): array
    {
        return $this->parameterGroups;
    }

    public function version(): ?Version
    {
        return $this->version;
    }

    public function withParameter(#[SensitiveParameter] Parameter $parameter): self
    {
        $this->assertThatAllConditionalValuesAreValid($parameter);

        $template = clone $this;
        $template->parameters[$parameter->name()] = $parameter;

        return $template;
    }

    /**
     * @param non-empty-string $name
     */
    public function withRemovedParameter(string $name): self
    {
        $template = clone $this;
        unset($template->parameters[$name]);

        return $template;
    }

    public function withParameterGroup(#[SensitiveParameter] ParameterGroup $parameterGroup): self
    {
        $template = clone $this;
        $template->parameterGroups[$parameterGroup->name()] = $parameterGroup;

        return $template;
    }

    public function withRemovedParameterGroup(string $name): self
    {
        $template = clone $this;
        unset($template->parameterGroups[$name]);

        return $template;
    }

    public function withCondition(Condition $condition): self
    {
        $template = clone $this;
        $template->conditions[] = $condition;

        return $template;
    }

    /**
     * @return list<non-empty-string>
     */
    public function conditionNames(): array
    {
        return array_values(array_unique(
            array_map(static fn(Condition $c): string => $c->name(), $this->conditions),
        ));
    }

    /**
     * @param non-empty-string $name
     */
    public function withRemovedCondition(string $name): self
    {
        $template = clone $this;
        $template->conditions = array_values(
            array_filter($this->conditions, static fn(Condition $c): bool => $c->name() !== $name),
        );

        return $template;
    }

    /**
     * @return array{
     *      conditions: list<RemoteConfigConditionShape>|null,
     *      parameters: array<int|non-empty-string, RemoteConfigParameterShape>|null,
     *      parameterGroups: array<int|non-empty-string, RemoteConfigParameterGroupShape>|null
     *  }
     */
    public function jsonSerialize(): array
    {
        $conditions = array_map(fn(Condition $c): array => $c->jsonSerialize(), $this->conditions);
        $parameters = array_map(fn(Parameter $p): array => $p->jsonSerialize(), $this->parameters);
        $parameterGroups = array_map(fn(ParameterGroup $p): array => $p->jsonSerialize(), $this->parameterGroups);

        return [
            'conditions' => $conditions !== [] ? $conditions : null,
            'parameters' => $parameters !== [] ? $parameters : null,
            'parameterGroups' => $parameterGroups !== [] ? $parameterGroups : null,
        ];
    }

    /**
     * @param non-empty-string $name
     * @param RemoteConfigParameterShape $data
     */
    private static function buildParameter(string $name, array $data): Parameter
    {
        $valueType = ParameterValueType::tryFrom($data['valueType'] ?? '') ?? ParameterValueType::UNSPECIFIED;

        $parameter = Parameter::named($name, $data['defaultValue'] ?? null, $valueType)
            ->withDescription($data['description'] ?? '')
        ;

        foreach (($data['conditionalValues'] ?? []) as $key => $conditionalValueData) {
            $parameter = $parameter->withConditionalValue(new ConditionalValue((string) $key, ParameterValue::fromArray($conditionalValueData)));
        }

        return $parameter;
    }

    /**
     * @param non-empty-string $name
     * @param RemoteConfigParameterGroupShape $parameterGroupData
     */
    private static function buildParameterGroup(string $name, array $parameterGroupData): ParameterGroup
    {
        $parameters = [];
        foreach ($parameterGroupData['parameters'] ?? [] as $parameterName => $parameterData) {
            $parameterName = (string) $parameterName;
            $parameters[$parameterName] = self::buildParameter($parameterName, $parameterData);
        }

        return ParameterGroup::fromParameters($name, $parameterGroupData['description'] ?? '', $parameters);
    }

    private function checkParameterConditions(): void
    {
        if ($this->parameters === []) {
            return;
        }

        $conditionNameSet = array_flip($this->conditionNames());
        foreach ($this->parameters as $parameter) {
            $this->assertThatAllConditionalValuesAreValid($parameter, $conditionNameSet);
        }
    }

    private function checkGroupConditions(): void
    {
        if ($this->parameterGroups === []) {
            return;
        }

        $conditionNameSet = array_flip($this->conditionNames());
        foreach ($this->parameterGroups as $group) {
            foreach ($group->parameters() as $parameter) {
                $this->assertThatAllConditionalValuesAreValid($parameter, $conditionNameSet);
            }
        }
    }

    /**
     * @param array<non-empty-string, int>|null $conditionNameSet
     */
    private function assertThatAllConditionalValuesAreValid(#[SensitiveParameter] Parameter $parameter, #[SensitiveParameter] ?array $conditionNameSet = null): void
    {
        $conditionalValues = $parameter->conditionalValues();

        if ($conditionalValues === []) {
            return;
        }

        $conditionNameSet ??= array_flip($this->conditionNames());

        foreach ($conditionalValues as $conditionalValue) {
            if (!isset($conditionNameSet[$conditionalValue->conditionName()])) {
                throw new InvalidArgumentException(sprintf(
                    'The conditional value of the parameter named "%s" refers to a condition "%s" which does not exist.',
                    $parameter->name(),
                    $conditionalValue->conditionName(),
                ));
            }
        }
    }
}

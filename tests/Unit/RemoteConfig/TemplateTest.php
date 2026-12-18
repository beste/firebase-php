<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\RemoteConfig;

use Kreait\Firebase\Exception\InvalidArgumentException;
use Kreait\Firebase\RemoteConfig\Condition;
use Kreait\Firebase\RemoteConfig\ConditionalValue;
use Kreait\Firebase\RemoteConfig\ExperimentValue;
use Kreait\Firebase\RemoteConfig\Parameter;
use Kreait\Firebase\RemoteConfig\ParameterGroup;
use Kreait\Firebase\RemoteConfig\ParameterValue;
use Kreait\Firebase\RemoteConfig\TagColor;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\RemoteConfig\Version;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * @internal
 */
final class TemplateTest extends TestCase
{
    public function testGetDefaultEtag(): void
    {
        $this->assertSame('*', Template::new()->etag());
    }

    public function testDefaultVersionIsNull(): void
    {
        $this->assertNotInstanceOf(Version::class, Template::new()->version());
    }

    public function testCreateWithInvalidConditionalValue(): void
    {
        $parameter = Parameter::named('foo')
            ->withConditionalValue(ConditionalValue::basedOn('non_existing_condition'))
        ;

        $this->expectException(InvalidArgumentException::class);
        Template::new()->withParameter($parameter);
    }

    /**
     * @see https://github.com/beste/firebase-php/issues/218
     */
    public function testConditionNamesAreImportedCorrectlyWhenUsingFromArray(): void
    {
        $given = ['conditions' => [['name' => 'foo', 'expression' => '"true"']]];

        $template = Template::fromArray($given);

        $parameter = Parameter::named('param')->withConditionalValue(ConditionalValue::basedOn('foo'));

        $template = $template->withParameter($parameter);

        $condition = $template->conditions()[0];
        $this->assertSame('foo', $condition->name());
        $this->assertSame('"true"', $condition->expression());

        $this->assertSame('foo', $template->parameters()['param']->conditionalValues()[0]->conditionName());
    }

    public function testWithFluidConfiguration(): void
    {
        $german = Condition::named('lang_german')
            ->withExpression("device.language in ['de', 'de_AT', 'de_CH']")
            ->withTagColor(TagColor::ORANGE)
        ;

        $french = Condition::named('lang_french')
            ->withExpression("device.language in ['fr', 'fr_CA', 'fr_CH']")
            ->withTagColor(TagColor::GREEN)
        ;

        $germanWelcomeMessage = ConditionalValue::basedOn($german)->withValue('Willkommen!');
        $frenchWelcomeMessage = ConditionalValue::basedOn($french)->withValue('Bienvenu!');

        $welcomeMessageParameter = Parameter::named('welcome_message')
            ->withDefaultValue('Welcome!')
            ->withDescription('This is a welcome message')
            ->withConditionalValue($germanWelcomeMessage)
            ->withConditionalValue($frenchWelcomeMessage)
        ;

        $uiColors = ParameterGroup::named('ui_colors')
            ->withDescription('Some colors for the UI')
            ->withParameter(Parameter::named('primary_color')->withDefaultValue('blue'))
            ->withParameter(Parameter::named('secondary_color')->withDefaultValue('green'))
        ;

        $template = Template::new()
            ->withCondition($german)
            ->withCondition($french)
            ->withParameter($welcomeMessageParameter)
            ->withParameterGroup($uiColors)
        ;

        $conditionNames = array_map(static fn(Condition $c): string => $c->name(), $template->conditions());

        $this->assertContains('lang_german', $conditionNames);
        $this->assertContains('lang_french', $conditionNames);
        $this->assertSame($welcomeMessageParameter, $template->parameters()['welcome_message']);
        $this->assertSame($uiColors, $template->parameterGroups()['ui_colors']);
    }

    public function testParametersCanBeRemoved(): void
    {
        $template = Template::new()
            ->withParameter(Parameter::named('foo'))
            ->withRemovedParameter('foo')
        ;

        $this->assertSame([], $template->parameters());
    }

    public function testParameterGroupsCanBeRemoved(): void
    {
        $template = Template::new()
            ->withParameterGroup(ParameterGroup::named('group'))
            ->withRemovedParameterGroup('group')
        ;

        $this->assertSame([], $template->parameterGroups());
    }

    /**
     * @see https://github.com/beste/firebase-php/issues/1132
     */
    public function testEmptyParameterGroupsCanBeImported(): void
    {
        $template = Template::fromArray(['parameterGroups' => ['empty' => []]]);

        $this->assertSame([], $template->parameterGroups()['empty']->parameters());
    }

    public function testPersonalizationValuesAreImportedInDefaultValues(): void
    {
        $data = [
            'parameters' => [
                'foo' => [
                    'defaultValue' => [
                        'personalizationValue' => [
                            'personalizationId' => 'id',
                        ],
                    ],
                ],
            ],
        ];

        $template = Template::fromArray($data);
        $this->assertArrayHasKey('foo', $parameters = $template->parameters());
        $defaultValue = $parameters['foo']->defaultValue();

        $this->assertInstanceOf(ParameterValue::class, $defaultValue);
        $this->assertArrayHasKey('personalizationValue', $array = $defaultValue->toArray());
        $this->assertSame('id', $array['personalizationValue']['personalizationId']);
    }

    public function testPersonalizationValuesAreImportedInConditionalValues(): void
    {
        $data = [
            'conditions' => [
                [
                    'name' => 'condition',
                    'expression' => "device.language in ['de', 'de_AT', 'de_CH']",
                ],
            ],
            'parameters' => [
                'foo' => [
                    'conditionalValues' => [
                        'condition' => [
                            'personalizationValue' => [
                                'personalizationId' => 'id',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $template = Template::fromArray($data);
        $this->assertArrayHasKey('foo', $parameters = $template->parameters());

        $conditionalValues = $parameters['foo']->conditionalValues();
        $this->assertArrayHasKey(0, $conditionalValues);

        $this->assertArrayHasKey('personalizationValue', $array = $conditionalValues[0]->toArray());
        $this->assertSame('id', $array['personalizationValue']['personalizationId']);
    }

    public function testExperimentValuesAreImportedInDefaultValues(): void
    {
        $data = [
            'parameters' => [
                'foo' => [
                    'defaultValue' => [
                        'experimentValue' => [
                            'experimentId' => 'abt_1',
                            'variantValue' => [
                                ['variantId' => 'first', 'value' => 'foo'],
                                ['variantId' => 'second', 'value' => 'bar'],
                            ],
                            'exposurePercent' => 50,
                        ],
                    ],
                ],
            ],
        ];

        $template = Template::fromArray($data);
        $this->assertArrayHasKey('foo', $parameters = $template->parameters());
        $defaultValue = $parameters['foo']->defaultValue();

        $this->assertInstanceOf(ParameterValue::class, $defaultValue);
        $this->assertSame($data['parameters']['foo']['defaultValue'], $defaultValue->toArray());
    }

    public function testExperimentValuesAreImportedInConditionalValues(): void
    {
        $data = [
            'conditions' => [
                [
                    'name' => 'condition',
                    'expression' => 'true',
                ],
            ],
            'parameters' => [
                'foo' => [
                    'conditionalValues' => [
                        'condition' => [
                            'experimentValue' => [
                                'experimentId' => 'abt_1',
                                'variantValue' => [
                                    ['variantId' => 'first', 'value' => ''],
                                    ['variantId' => 'second', 'noChange' => true],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $template = Template::fromArray($data)
            ->withParameter(Parameter::named('unrelated', 'changed'))
        ;
        $this->assertArrayHasKey('foo', $parameters = $template->parameters());

        $conditionalValues = $parameters['foo']->conditionalValues();
        $this->assertArrayHasKey(0, $conditionalValues);
        $expected = $data['parameters']['foo']['conditionalValues']['condition'];

        $this->assertSame($expected, $conditionalValues[0]->toArray());
        $this->assertSame($expected, $conditionalValues[0]->value());
    }

    public function testExperimentValuesCanBeUsedInFluidConfiguration(): void
    {
        $data = [
            'experimentId' => 'abt_1',
            'variantValue' => [
                ['variantId' => 'first', 'value' => 'foo'],
                ['variantId' => 'second', 'noChange' => true],
            ],
            'exposurePercent' => 50,
        ];

        $experiment = ExperimentValue::fromArray($data);
        $value = ParameterValue::withExperimentValue($experiment);
        $condition = Condition::named('condition')->withExpression('true');
        $parameter = Parameter::named('foo')
            ->withDefaultValue($value->toArray())
            ->withConditionalValue(ConditionalValue::basedOn($condition)->withValue($value))
        ;

        $template = Template::new()
            ->withCondition($condition)
            ->withParameterGroup(ParameterGroup::named('group')->withParameter($parameter))
        ;

        $parameters = $template->parameterGroups()['group']->parameters();
        $this->assertArrayHasKey('foo', $parameters);
        $defaultValue = $parameters['foo']->defaultValue();

        $this->assertInstanceOf(ParameterValue::class, $defaultValue);
        $this->assertSame(['experimentValue' => $data], $defaultValue->toArray());
        $this->assertSame(['experimentValue' => $data], $parameters['foo']->conditionalValues()[0]->toArray());
    }

    public function testItProvidesConditionNames(): void
    {
        $this->assertEqualsCanonicalizing(
            ['first', 'second', 'third'],
            Template::new()
                ->withCondition(Condition::named('first'))
                ->withCondition(Condition::named('second'))
                ->withCondition(Condition::named('third'))
                ->conditionNames(),
        );
    }

    public function testConditionsCanBeRemoved(): void
    {
        $this->assertEqualsCanonicalizing(
            ['first', 'third'],
            Template::new()
                ->withCondition(Condition::named('first'))
                ->withCondition(Condition::named('second'))
                ->withCondition(Condition::named('third'))
                ->withRemovedCondition('second')
                ->conditionNames(),
        );
    }

    public function testExplicitEmptyEtagIsPreserved(): void
    {
        $this->assertSame('', Template::fromArray([], '')->etag());
    }

    public function testMutatorsReturnNewInstancesAndSerializePopulatedSections(): void
    {
        $empty = Template::new();
        $this->assertSame([
            'conditions' => null,
            'parameters' => null,
            'parameterGroups' => null,
        ], $empty->jsonSerialize());

        $withCondition = $empty->withCondition(Condition::named('c1')->withExpression('true'));
        $withParameter = $withCondition->withParameter(Parameter::named('p1', 'v1'));
        $withGroup = $withParameter->withParameterGroup(ParameterGroup::named('g1'));

        $this->assertNotSame($empty, $withCondition);
        $this->assertSame([], $empty->conditions());
        $this->assertNotSame($withCondition, $withParameter);
        $this->assertSame([], $withCondition->parameters());
        $this->assertNotSame($withParameter, $withGroup);
        $this->assertSame([], $withParameter->parameterGroups());

        $serialized = $withGroup->jsonSerialize();
        $this->assertNotNull($serialized['conditions']);
        $this->assertNotNull($serialized['parameters']);
        $this->assertNotNull($serialized['parameterGroups']);

        $withoutParameter = $withGroup->withRemovedParameter('p1');
        $withoutGroup = $withoutParameter->withRemovedParameterGroup('g1');
        $withoutCondition = $withoutGroup->withRemovedCondition('c1');

        $this->assertNotSame($withGroup, $withoutParameter);
        $this->assertArrayHasKey('p1', $withGroup->parameters());
        $this->assertNotSame($withoutParameter, $withoutGroup);
        $this->assertArrayHasKey('g1', $withoutParameter->parameterGroups());
        $this->assertNotSame($withoutGroup, $withoutCondition);
        $this->assertSame(['c1'], $withoutGroup->conditionNames());
    }

    public function testIncompleteDraftWithGroupedParameterCanBeReloadedAndCompleted(): void
    {
        $parameter = Parameter::named('flag')->withConditionalValue(ConditionalValue::basedOn('enabled')->withValue('yes'));
        $group = ParameterGroup::named('group')->withParameter($parameter);
        $draft = Template::new()->withParameterGroup($group);

        $reloaded = Template::fromArray($draft->jsonSerialize());
        $completed = $reloaded->withCondition(Condition::named('enabled'));

        $this->assertSame(['group' => $group->jsonSerialize()], $completed->jsonSerialize()['parameterGroups']);
        $this->assertSame($completed->jsonSerialize(), Template::forRequest($completed)->jsonSerialize());
    }

    public function testAConditionCanBeAddedAfterItsParameterGroup(): void
    {
        $parameter = Parameter::named('flag')->withConditionalValue(ConditionalValue::basedOn('enabled')->withValue('yes'));
        $group = ParameterGroup::named('group')->withParameter($parameter);
        $draft = Template::new()->withParameterGroup($group);
        $this->assertSame(['group' => $group->jsonSerialize()], $draft->jsonSerialize()['parameterGroups']);

        $data = $draft->withCondition(Condition::named('enabled'))->jsonSerialize();
        $this->assertSame(['group' => $group->jsonSerialize()], $data['parameterGroups']);
        $this->assertSame($data, Template::fromArray($data)->jsonSerialize());
    }
}

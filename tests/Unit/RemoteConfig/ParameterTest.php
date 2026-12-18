<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\RemoteConfig;

use Kreait\Firebase\RemoteConfig\Parameter;
use Kreait\Firebase\RemoteConfig\ParameterValue;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ParameterTest extends TestCase
{
    public function testCreateWithImplicitDefaultValue(): void
    {
        $parameter = Parameter::named('empty');

        $this->assertNotInstanceOf(ParameterValue::class, $parameter->defaultValue());
    }

    public function testCreateWithDefaultValue(): void
    {
        $parameter = Parameter::named('with_default_foo', 'foo');

        $defaultValue = $parameter->defaultValue();

        $this->assertInstanceOf(ParameterValue::class, $defaultValue);
        $this->assertSame(['value' => 'foo'], $defaultValue->toArray());
    }

    public function testCreateWithDescription(): void
    {
        $parameter = Parameter::named('something')->withDescription('description');

        $this->assertSame('description', $parameter->description());
    }

    public function testParameterValueRoundTripsInAppDefaultAndRolloutValue(): void
    {
        $inAppDefault = ParameterValue::fromArray(['useInAppDefault' => true]);
        $this->assertSame(['useInAppDefault' => true], $inAppDefault->toArray());

        $rollout = ParameterValue::fromArray([
            'rolloutValue' => [
                'rolloutId' => 'rollout-1',
                'value' => 'enabled',
                'percent' => 50,
            ],
        ]);
        $this->assertSame([
            'rolloutValue' => [
                'rolloutId' => 'rollout-1',
                'value' => 'enabled',
                'percent' => 50,
            ],
        ], $rollout->toArray());
    }
}

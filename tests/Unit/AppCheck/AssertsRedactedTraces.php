<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit\AppCheck;

use Kreait\Firebase\AppCheck\DecodedAppCheckToken;
use SensitiveParameterValue;

use function is_array;
use function is_string;

/**
 * @internal
 */
trait AssertsRedactedTraces
{
    /**
     * @param array<mixed> $trace
     */
    private function assertTraceDoesNotContainSecret(array $trace, string $secret, bool &$sawRedactedArg): void
    {
        foreach ($trace as $value) {
            if ($value instanceof SensitiveParameterValue) {
                $sawRedactedArg = true;

                continue;
            }

            $this->assertNotInstanceOf(DecodedAppCheckToken::class, $value);

            if (is_string($value)) {
                $this->assertStringNotContainsString($secret, $value);

                continue;
            }

            if (is_array($value)) {
                $this->assertTraceDoesNotContainSecret($value, $secret, $sawRedactedArg);
            }
        }
    }
}

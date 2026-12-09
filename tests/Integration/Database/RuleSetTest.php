<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration\Database;

use Kreait\Firebase\Database\RuleSet;
use Kreait\Firebase\Database\UrlBuilder;
use Kreait\Firebase\Tests\Integration\DatabaseTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 */
#[Group('database-emulator')]
#[Group('emulator')]
final class RuleSetTest extends DatabaseTestCase
{
    /**
     * @see https://github.com/beste/firebase-php/issues/705
     */
    public function testUpdateAndGetRuleSetPreservesIndexLists(): void
    {
        $rules = RuleSet::private()->getRules();
        $rules['rules'][self::$refPrefix] = [
            'value1' => ['.indexOn' => ['ab']],
            'value2' => ['.indexOn' => ['cd', 'ef']],
        ];

        $ruleSet = RuleSet::fromArray($rules);

        try {
            self::$db->updateRules($ruleSet);

            $this->assertEqualsCanonicalizing($ruleSet->getRules(), self::$db->getRuleSet()->getRules());

            $response = self::$apiClient->get(
                UrlBuilder::create((string) self::$db->getReference()->getUri())->getUrl('/.settings/rules.json'),
            );

            $this->assertSame(200, $response->getStatusCode());
            // Assert that the returned JSON doesn't contain objects with integer keys instead of lists
            $this->assertDoesNotMatchRegularExpression('/\d:/', (string) $response->getBody());
        } finally {
            self::$db->updateRules(RuleSet::private());
        }
    }
}

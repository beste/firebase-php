<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Integration;

use Beste\Json;
use Kreait\Firebase\Contract\RemoteConfig;
use Kreait\Firebase\Exception\RemoteConfig\ValidationFailed;
use Kreait\Firebase\Exception\RemoteConfig\VersionMismatch;
use Kreait\Firebase\RemoteConfig\Condition;
use Kreait\Firebase\RemoteConfig\ParameterGroup;
use Kreait\Firebase\RemoteConfig\ParameterValueType;
use Kreait\Firebase\RemoteConfig\Template;
use Kreait\Firebase\RemoteConfig\UpdateOrigin;
use Kreait\Firebase\RemoteConfig\UpdateType;
use Kreait\Firebase\RemoteConfig\Version;
use Kreait\Firebase\Tests\IntegrationTestCase;
use Override;

use function iterator_to_array;

/**
 * @internal
 */
final class RemoteConfigTest extends IntegrationTestCase
{
    private const string TEMPLATE_CONFIG = <<<'CONFIG'
        {
            "conditions": [
                {"name": "lang_german", "expression": "device.language in ['de', 'de_AT', 'de_CH']", "tagColor": "ORANGE"},
                {"name": "lang_french", "expression": "device.language in ['fr', 'fr_CA', 'fr_CH']", "tagColor": "GREEN"},
                {"name": "user_exists", "expression": "true", "tagColor": "TEAL"}
            ],
            "parameters": {
                "welcome_message": {
                    "defaultValue": {"value": "Welcome!"},
                    "conditionalValues": {
                        "lang_german": {"value": "Willkommen!"},
                        "lang_french": {"value": "Bienvenu!"}
                    },
                    "description": "This is a welcome message"
                },
                "no_value_type": {"defaultValue": "1"},
                "unspecified_value_type": {"defaultValue": "1", "valueType": "PARAMETER_VALUE_TYPE_UNSPECIFIED"},
                "string_value_type": {"defaultValue": "1", "valueType": "STRING"},
                "numeric_value_type": {"defaultValue": "1", "valueType": "NUMBER"},
                "boolean_value_type": {"defaultValue": "true", "valueType": "BOOLEAN"},
                "json_value_type": {"defaultValue": "{\"key\": \"value\"}", "valueType": "JSON"},
                "is_ready_for_rollout": {
                    "defaultValue": "false",
                    "valueType": "BOOLEAN",
                    "conditionalValues": {
                        "lang_german": {"value": "false"},
                        "user_exists": {"rollout_id": "rollout_2", "value": "true", "percent": 50}
                    }
                }
            },
            "parameterGroups": {
                "welcome_messages": {
                    "description": "A group of parameters",
                    "parameters": {
                        "welcome_message_new_users": {
                            "defaultValue": {"value": "Welcome, new user!"},
                            "conditionalValues": {
                                "lang_german": {"value": "Willkommen, neuer Benutzer!"},
                                "lang_french": {"value": "Bienvenu, nouvel utilisateur!"}
                            },
                            "description": "This is a welcome message for new users"
                        }
                    }
                }
            }
        }
        CONFIG;

    private static RemoteConfig $remoteConfig;

    private static Template $template;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$remoteConfig = self::$factory->createRemoteConfig();
        self::$template = Template::fromArray(Json::decode(self::TEMPLATE_CONFIG, true));
    }

    public function testPublishGetListAndRollbackLifecycle(): void
    {
        // Force publish & fetch active template
        self::$remoteConfig->publish(self::$template);
        $published = self::$remoteConfig->get();

        $parameters = $published->parameters();
        $this->assertSameSize(self::$template->parameters(), $parameters);
        $this->assertSame(ParameterValueType::STRING, $parameters['no_value_type']->valueType());
        $this->assertSame(ParameterValueType::STRING, $parameters['unspecified_value_type']->valueType());
        $this->assertSame(ParameterValueType::STRING, $parameters['string_value_type']->valueType());
        $this->assertSame(ParameterValueType::NUMBER, $parameters['numeric_value_type']->valueType());
        $this->assertSame(ParameterValueType::BOOL, $parameters['boolean_value_type']->valueType());
        $this->assertSame(ParameterValueType::JSON, $parameters['json_value_type']->valueType());
        $this->assertSameSize(self::$template->conditions(), $published->conditions());
        $this->assertSameSize(self::$template->conditionNames(), $published->conditionNames());

        $firstVersion = $published->version();
        $this->assertInstanceOf(Version::class, $firstVersion);
        $this->assertSame(UpdateType::FORCED_UPDATE, (string) $firstVersion->updateType());
        $this->assertSame(UpdateOrigin::REST_API, (string) $firstVersion->updateOrigin());

        // Get by explicit version
        $byVersion = self::$remoteConfig->get($firstVersion);
        $this->assertTrue($firstVersion->versionNumber()->equalsTo($byVersion->version()?->versionNumber()));

        // Publishing with current ETag creates a new version; reusing the stale ETag fails with VersionMismatch
        self::$remoteConfig->publish($published);

        try {
            self::$remoteConfig->publish($published);
            $this->fail('Expected VersionMismatch when publishing with an outdated ETag.');
        } catch (VersionMismatch) {
            // Expected
        }

        // List recent versions with filters, getVersion, and rollback to $firstVersion
        $versions = iterator_to_array(self::$remoteConfig->listVersions([
            'startingAt' => $firstVersion->updatedAt()->modify('-2 months'),
            'endingAt' => $firstVersion->updatedAt()->modify('+5 minutes'),
            'pageSize' => 2,
            'limit' => 2,
        ]));
        $this->assertCount(2, $versions);

        $latestNumber = $versions[0]->versionNumber();
        $this->assertTrue(self::$remoteConfig->getVersion($latestNumber)->versionNumber()->equalsTo($latestNumber));

        $rolledBack = self::$remoteConfig->rollbackToVersion($firstVersion->versionNumber())->version();
        $this->assertInstanceOf(Version::class, $rolledBack);
        $this->assertFalse($rolledBack->versionNumber()->equalsTo($latestNumber));
        $this->assertTrue($rolledBack->rollbackSource()?->equalsTo($firstVersion->versionNumber()) ?? false);
    }

    public function testValidateTemplates(): void
    {
        self::$remoteConfig->validate(self::$template);
        self::$remoteConfig->validate(Template::new());
        // Regression for https://github.com/beste/firebase-php/issues/1164
        self::$remoteConfig->validate(Template::new()->withParameterGroup(ParameterGroup::named('empty')));

        $invalidTemplate = Template::new()->withCondition(
            Condition::fromArray([
                'name' => 'invalid_condition',
                'expression' => 'invalid === expression ???',
            ]),
        );

        $this->expectException(ValidationFailed::class);
        self::$remoteConfig->validate($invalidTemplate);
    }
}

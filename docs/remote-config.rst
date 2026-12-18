#############
Remote Config
#############

Change the behavior and appearance of your app without publishing an app update.

Firebase Remote Config is a cloud service that lets you change the behavior and appearance of your app without
requiring users to download an app update. When using Remote Config, you create in-app default values that
control the behavior and appearance of your app.

Before you start, please read about Firebase Remote Config in the official documentation:

- `Firebase Remote Config <https://firebase.google.com/docs/remote-config/>`_

****************
Before you begin
****************

Make sure the Firebase Remote Config API is enabled for your project:

1. Open the `Firebase Remote Config API page <https://console.developers.google.com/apis/api/firebaseremoteconfig.googleapis.com/overview?project=_>`_ in the Google Cloud console.
2. When prompted, select your Firebase project. (Every Firebase project has a corresponding project in Google Cloud.)
3. Click Enable if the API is not already enabled.

*****************************************
Initializing the Remote Config component
*****************************************

.. code-block:: php

   $remoteConfig = $factory->createRemoteConfig();

*********************
Get the Remote Config
*********************

.. code-block:: php

    $template = $remoteConfig->get(); // Returns a Kreait\Firebase\RemoteConfig\Template
    $version = $template->version(); // Returns a Kreait\Firebase\RemoteConfig\Version
    $template = $remoteConfig->get($version->versionNumber()); // Returns a Kreait\Firebase\RemoteConfig\Template with the specified version

**************************
Create a new Remote Config
**************************

.. code-block:: php

    use Kreait\Firebase\RemoteConfig;

    $template = RemoteConfig\Template::new();

***************
Add a condition
***************

.. code-block:: php

    use Kreait\Firebase\RemoteConfig\Condition;
    use Kreait\Firebase\RemoteConfig\TagColor;

    $germanLanguageCondition = Condition::named('lang_german')
        ->withExpression("device.language in ['de', 'de_AT', 'de_CH']")
        ->withTagColor(TagColor::ORANGE); // The TagColor is optional

    $frenchLanguageCondition = Condition::named('lang_french')
        ->withExpression("device.language in ['fr', 'fr_CA', 'fr_CH']")
        ->withTagColor(TagColor::GREEN);

    $template = $template
        ->withCondition($germanLanguageCondition)
        ->withCondition($frenchLanguageCondition)
    ;

    $conditionNames = $template->conditionNames();
    // Returns ['lang_german', 'lang_french']


***************
Add a parameter
***************

.. code-block:: php

    use Kreait\Firebase\RemoteConfig;
    use Kreait\Firebase\RemoteConfig\ParameterValueType;

    $welcomeMessageParameter = RemoteConfig\Parameter::named('welcome_message')
        ->withDefaultValue('Welcome!')
        ->withDescription('This is a welcome message') // optional
        ->withValueType(ParameterValueType::STRING);

Parameter Value Types
---------------------

.. code-block:: php

    use Kreait\Firebase\RemoteConfig\Parameter;
    use Kreait\Firebase\RemoteConfig\ParameterValueType;

    Parameter::named('string_parameter')
        ->withDefaultValue('Welcome!')
        ->withValueType(ParameterValueType::STRING);

    Parameter::named('boolean_parameter')
        ->withDefaultValue('true')
        ->withValueType(ParameterValueType::BOOL);

    Parameter::named('numeric_parameter')
        ->withDefaultValue('5')
        ->withValueType(ParameterValueType::NUMBER);

    Parameter::named('json_parameter')
        ->withDefaultValue('{"foo": "bar"}')
        ->withValueType(ParameterValueType::JSON);

******************
Conditional values
******************

.. code-block:: php

    use Kreait\Firebase\RemoteConfig;

    $germanLanguageCondition = RemoteConfig\Condition::named('lang_german')
        ->withExpression("device.language in ['de', 'de_AT', 'de_CH']");

    $germanWelcomeMessage = RemoteConfig\ConditionalValue::basedOn($germanLanguageCondition)->withValue('Willkommen!');

    $welcomeMessageParameter = RemoteConfig\Parameter::named('welcome_message')
            ->withDefaultValue('Welcome!')
            ->withConditionalValue($germanWelcomeMessage);

    $template = $template
        ->withCondition($germanLanguageCondition)
        ->withParameter($welcomeMessageParameter);

.. note::
    When you use a conditional value, make sure to add the corresponding condition to the template first.

****************
Parameter Groups
****************

.. code-block:: php

    use Kreait\Firebase\RemoteConfig;

    $uiColors = RemoteConfig\ParameterGroup::named('UI Colors')
        ->withDescription('Remote configurable UI colors')
        ->withParameter(RemoteConfig\Parameter::named('Primary Color')->withDefaultValue('blue'))
        ->withParameter(RemoteConfig\Parameter::named('Secondary Color')->withDefaultValue('red'))
    ;

    $template = $template->withParameterGroup($uiColors);

*******************************
Removing Remote Config Elements
*******************************

You can remove elements from a Remote Config template with the following methods:

.. code-block:: php

    $template = Template::new()
        ->withCondition(Condition::named('condition'))
        ->withParameter(Parameter::named('parameter'))
        ->withParameterGroup(ParameterGroup::named('group'));

    $template = $template
        ->withRemovedCondition('condition')
        ->withRemovedParameter('parameter')
        ->withRemovedParameterGroup('group');

**********
Validation
**********

Use ``validate()`` to check a template without publishing it. You can serialize a draft before
adding all its conditions. When you validate or publish a ``Template``, the SDK rejects missing
conditions with ``ValidationFailed`` before sending a request.

.. code-block:: php

    use Kreait\Firebase\Exception\InvalidArgumentException;
    use Kreait\Firebase\Exception\RemoteConfigException;

    try {
        $remoteConfig->validate($template);
    } catch (InvalidArgumentException|RemoteConfigException $e) {
        echo $e->getMessage();
    }

.. note::
    ``Kreait\Firebase\Exception\RemoteConfig\ValidationFailed`` implements ``RemoteConfigException``.
    ``Template::fromArray()`` throws ``InvalidArgumentException`` for unknown conditions on top-level
    parameters while still allowing drafts whose grouped parameters refer to conditions added later.
    When you pass an array directly to ``validate()`` or ``publish()``, a missing condition on a
    top-level parameter raises ``InvalidArgumentException`` during import; a grouped parameter raises
    ``ValidationFailed``.

*************************
Publish the Remote Config
*************************

Edit the template returned by ``get()`` to keep its ETag. When Firebase includes an ``ETag`` header
in the response, publishing that template sends ``If-Match: <etag>`` so concurrent updates fail with
``VersionMismatch``. If the response omits an ``ETag`` header, ``$template->etag()`` falls back to
``'*'``, which sends ``If-Match: *``. Check for a non-wildcard ETag before publishing when you need
strict concurrency protection.

.. code-block:: php

    use Kreait\Firebase\Exception\InvalidArgumentException;
    use Kreait\Firebase\Exception\RemoteConfigException;

    if ($template->etag() === '*') {
        throw new \RuntimeException('Missing ETag; refusing to overwrite concurrent changes.');
    }

    try {
        $remoteConfig->publish($template);
    } catch (InvalidArgumentException|RemoteConfigException $e) {
        echo $e->getMessage();
    }

.. warning::
    Publishing a plain array or a new template uses ``If-Match: *`` and can overwrite concurrent
    changes. If you edit an array, keep the ETag from the version you started with.

.. code-block:: php

    use Kreait\Firebase\RemoteConfig\Template;

    $current = $remoteConfig->get();
    $data = $current->jsonSerialize();
    // Edit $data here.
    $remoteConfig->publish(Template::fromArray($data, $current->etag()));

*********************
Remote Config history
*********************

Firebase provides a change history for published Remote Config templates.

The following properties are available from a ``Kreait\Firebase\RemoteConfig\Version`` object:

.. code-block:: php

    $version->versionNumber();
    $version->user(); // The user/service account that performed the change
    $version->description();
    $version->updatedAt();
    $version->updateOrigin();
    $version->updateType();
    $version->rollBackSource();


List versions
-------------

To enhance performance and prevent memory issues when retrieving a huge amount of versions,
this method returns a `Generator <https://www.php.net/manual/en/language.generators.overview.php>`_.

.. code-block:: php

    foreach ($remoteConfig->listVersions() as $version) {
        /** @var \Kreait\Firebase\RemoteConfig\Version $version */
        // ...
    }

    // or

    array_map(function (\Kreait\Firebase\RemoteConfig\Version $version) {
        // ...
    }, iterator_to_array($remoteConfig->listVersions()));

Filtering
---------

You can filter the results of ``RemoteConfig::listVersions()``:

.. code-block:: php

    use Kreait\Firebase\RemoteConfig\FindVersions;

    $query = FindVersions::all()
        // Versions created/updated after August 1st, 2019 at midnight
        ->startingAt(new DateTime('2019-08-01 00:00:00'))
        // Versions created/updated before August 7th, 2019 at the end of the day
        ->endingAt(new DateTime('2019-08-06 23:59:59'))
        // Versions with version numbers smaller than 3464
        ->upToVersion(VersionNumber::fromValue(3463))
        // Setting a page size can result in faster first results,
        // but results in more requests
        ->withPageSize(5)
        // Stop querying after the first 10 results
        ->withLimit(10)
    ;

    // Alternative array notation

    $query = [
        'startingAt' => '2019-08-01',
        'endingAt' => '2019-08-07',
        'upToVersion' => 9999,
        'pageSize' => 5,
        'limit' => 10,
    ];

    foreach ($remoteConfig->listVersions($query) as $version) {
        echo "Version number: {$version->versionNumber()}\n";
        echo "Last updated at {$version->updatedAt()->format('Y-m-d H:i:s')}\n";
        // ...
        echo "\n---\n";
    }

Get a specific version
----------------------

.. code-block:: php

    $version = $remoteConfig->getVersion($versionNumber);


Rollback to a version
---------------------

.. code-block:: php

    $template = $remoteConfig->rollbackToVersion($versionNumber);

Published events
----------------

The Remote Config component publishes the following events through the configured
:doc:`event dispatcher <events>`:

* ``Kreait\Firebase\RemoteConfig\Event\TemplatePublished`` is published by ``publish()``. It contains the returned
  ``publishedTemplate``, including its version metadata, and the resulting ``etag``.
* ``Kreait\Firebase\RemoteConfig\Event\TemplateRolledBack`` is published by ``rollbackToVersion()``. It contains the
  requested ``rollbackTargetVersionNumber`` and the resulting ``activeTemplate`` with its new version metadata.

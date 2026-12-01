.. _events:

######
Events
######

The SDK can dispatch events through a `PSR-14 event dispatcher <https://www.php-fig.org/psr/psr-14/>`_. Provide the
dispatcher to the factory before creating a component:

.. code-block:: php

    $factory = $factory->withEventDispatcher($eventDispatcher);

Events are dispatched synchronously after an operation has completed. Exceptions thrown by event listeners are
passed to the caller.

For example, with the `Symfony EventDispatcher <https://symfony.com/doc/current/event_dispatcher.html>`_:

.. code-block:: php

    use Kreait\Firebase\Messaging\Event\MessagesSent;
    use Symfony\Component\EventDispatcher\EventDispatcher;

    $eventDispatcher = new EventDispatcher();

    $eventDispatcher->addListener(
        MessagesSent::class,
        function (MessagesSent $event): void {
            $report = $event->report;
            $validateOnly = $event->validateOnly;
        },
    );

    $messaging = $factory
        ->withEventDispatcher($eventDispatcher)
        ->createMessaging();

****************
Published events
****************

Authentication (:doc:`authentication`, :doc:`user-management`):

* ``Kreait\Firebase\Auth\Event\UserCreated``
* ``Kreait\Firebase\Auth\Event\UserUpdated``
* ``Kreait\Firebase\Auth\Event\UserDeleted``
* ``Kreait\Firebase\Auth\Event\UsersDeleted``
* ``Kreait\Firebase\Auth\Event\CustomUserClaimsChanged``
* ``Kreait\Firebase\Auth\Event\EmailActionLinkSent``
* ``Kreait\Firebase\Auth\Event\RefreshTokensRevoked``

Cloud Messaging (:doc:`cloud-messaging`):

* ``Kreait\Firebase\Messaging\Event\MessagesSent``

Remote Config (:doc:`remote-config`):

* ``Kreait\Firebase\RemoteConfig\Event\TemplatePublished``
* ``Kreait\Firebase\RemoteConfig\Event\TemplateRolledBack``

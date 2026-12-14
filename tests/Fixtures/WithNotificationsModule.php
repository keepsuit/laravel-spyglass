<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Notifications\NotificationsModule;

trait WithNotificationsModule
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Off by default: on unless the boot config turns it off.
        $key = 'spyglass.modules.'.NotificationsModule::class.'.enabled';
        $app['config']->set($key, $app['config']->get($key, true));
        $this->enableModule($app, NotificationsModule::class);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'shop@example.com', 'name' => 'Shop']);
    }
}

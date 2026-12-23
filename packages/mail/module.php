<?php

declare(strict_types=1);

use Marko\Core\Plugin\OtherPlugins;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Plugin\DefaultSenderPlugin;

return [
    'plugins' => [
        MailerInterface::class => [
            'send' => [
                // DefaultSenderPlugin runs after the other plugins, so a plugin that sets a sender
                // wins over mail.from. A list that replaces this one should keep it after them.
                'before' => [
                    OtherPlugins::class,
                    DefaultSenderPlugin::class,
                ],
            ],
        ],
    ],
];

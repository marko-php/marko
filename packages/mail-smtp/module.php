<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Smtp\SmtpMailer;
use Marko\Mail\Smtp\SmtpMailerFactory;
use Marko\Mail\Smtp\SmtpTransport;
use Marko\Mail\Smtp\SocketInterface;
use Marko\Mail\Smtp\StreamSocket;

return [
    'bindings' => [
        SocketInterface::class => StreamSocket::class,
        MailerInterface::class => SmtpMailer::class,
    ],
    'arguments' => [
        SmtpMailer::class => [
            'transport' => fn (ContainerInterface $container): SmtpTransport => $container
                ->get(SmtpMailerFactory::class)
                ->connect(),
        ],
    ],
];

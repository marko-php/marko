<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exceptions\TransportException;
use Marko\Mail\Message;
use Marko\Tests\PackageApps\PackageCase;

// Server driver: the case checks the wiring and the failure against a closed port. No test of the
// integration-services group sends mail through a real server.
return new PackageCase(
    files: [
        'config/mail.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'smtp',
                'smtp' => [
                    'host' => '127.0.0.1',
                    'port' => 1,
                    'encryption' => 'tls',
                    'username' => null,
                    'password' => null,
                    'timeout' => 2,
                    'auth_mode' => 'login',
                ],
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $failure = null;

        try {
            // Resolving and sending share the try: the driver may connect in either step
            $app->container->get(MailerInterface::class)->send(
                Message::create()
                    ->to('ada@example.com')
                    ->from('team@example.com')
                    ->subject('Hello')
                    ->text('Hi'),
            );
        } catch (TransportException $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(TransportException::class)
            ->and($failure->getMessage())->toBe('Failed to connect to mail server.')
            ->and($failure->getContext())->toContain('127.0.0.1:1');
    },
);

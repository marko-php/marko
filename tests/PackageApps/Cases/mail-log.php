<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Log\Exceptions\MailLogException;
use Marko\Mail\Log\ProductionGuard;
use Marko\Mail\Message;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['log-file'],
    use: function (Application $app): void {
        $mailer = $app->container->get(MailerInterface::class);
        $guard = $app->container->get(ProductionGuard::class);

        $sent = $mailer->send(
            Message::create()
                ->to('ada@example.com')
                ->from('team@example.com')
                ->subject('Your receipt')
                ->text('Thanks for your order.'),
        );

        $files = glob(getcwd() . '/storage/logs/*.log') ?: [];
        $log = $files === [] ? '' : (string) file_get_contents($files[0]);

        // The interface resolves to an interceptor, so the driver shows in what it does: the log line
        expect($sent)->toBeTrue()
            ->and($log)->toContain('app.INFO: Email sent')
            ->toContain('"to":["ada@example.com"]')
            ->toContain('"subject":"Your receipt"')
            // Outside development only the envelope is logged, never the body
            ->not->toContain('Thanks for your order.')
            ->and(fn () => withIntegrationAppEnv('production', $guard->check(...)))
            ->toThrow(MailLogException::class);
    },
);

<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Mail\WelcomeSender;

return new PackageCase(
    with: ['mail-log', 'log-file'],
    env: ['MAIL_FROM_ADDRESS' => 'noreply@example.com'],
    files: [
        ...packageAppModule('PackageApps\\Mail\\'),
        'app/package-app/src/WelcomeSender.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Mail;

            use Marko\Mail\Contracts\MailerInterface;
            use Marko\Mail\Message;

            readonly class WelcomeSender
            {
                public function __construct(
                    private MailerInterface $mailer,
                ) {}

                public function welcome(
                    string $email,
                ): bool {
                    return $this->mailer->send(
                        Message::create()
                            ->to($email)
                            ->from('team@example.com', 'The Team')
                            ->subject('Welcome aboard')
                            ->html('<h1>Welcome, Ada</h1>'),
                    );
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $sender = $app->container->get(WelcomeSender::class);

        // The log mailer writes the bodies only in development
        $sent = withIntegrationAppEnv('local', fn (): bool => $sender->welcome('ada@example.com'));
        $command = runIntegrationCommand(
            $app,
            'mail:test',
            ['grace@example.com', '--subject=Ping', '--no-interaction'],
        );

        $files = glob(getcwd() . '/storage/logs/*.log') ?: [];
        $log = $files === [] ? '' : (string) file_get_contents($files[0]);

        expect($sent)->toBeTrue()
            ->and($command['exitCode'])->toBe(0, $command['output'])
            ->and($command['output'])->toContain('Email sent successfully!')
            ->and($log)->toContain('"to":["ada@example.com"]')
            ->toContain('"subject":"Welcome aboard"')
            ->toContain('"has_html":true')
            ->toContain('<h1>Welcome, Ada</h1>')
            ->toContain('"to":["grace@example.com"]')
            ->toContain('"subject":"Ping"');
    },
);

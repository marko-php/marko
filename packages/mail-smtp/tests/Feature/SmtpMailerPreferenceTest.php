<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp\Tests\Feature;

use Marko\Core\Application;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;
use Marko\Mail\Smtp\SmtpMailer;
use Marko\Mail\Smtp\SocketInterface;
use Marko\Mail\Smtp\Tests\Unit\Helpers;
use Marko\Mail\Smtp\Tests\Unit\MockSocket;
use Time\Duration;

/**
 * A socket that counts the connections opened through it, so a test can tell
 * when the application connects.
 */
class CountingMockSocket extends MockSocket
{
    public static int $connections = 0;

    public function __construct()
    {
        parent::__construct([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 OK",
        ]);
    }

    public function connect(
        string $host,
        int $port,
        ?string $encryption = null,
        ?Duration $timeout = null,
    ): void {
        self::$connections++;

        parent::connect($host, $port, $encryption, $timeout);
    }
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function smtpPreferenceProject(
    array $classes,
    ?string $moduleBindings = null,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-smtp-preference-' . bin2hex(random_bytes(6));
    $namespace = 'SmtpPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'mail', 'mail-smtp'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/mail.php",
        "<?php\n\nreturn ['smtp' => ['host' => 'smtp.example.com', 'encryption' => 'none']];\n",
    );

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    if ($moduleBindings !== null) {
        file_put_contents("$base/app/shop/module.php", $moduleBindings);
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by smtpPreferenceProject(). Symlinks are unlinked, never followed.
 */
function smtpPreferenceCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            smtpPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('SMTP mailer resolution', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            smtpPreferenceCleanup($this->base);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('uses the Preference of SmtpMailer for MailerInterface', function (): void {
        $project = smtpPreferenceProject([
            'AuditedMailer' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Mail\Smtp\SmtpMailer;

                #[Preference(replaces: SmtpMailer::class)]
                readonly class AuditedMailer extends SmtpMailer {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $this->app->container->instance(SocketInterface::class, Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 OK",
        ]));

        $mailer = $this->app->container->get(MailerInterface::class);

        expect($mailer)->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($mailer->getPluginTarget())->toBeInstanceOf($project['namespace'] . '\AuditedMailer');
    });

    it('uses the Preference of SmtpTransport inside the mailer', function (): void {
        $project = smtpPreferenceProject([
            'BounceTransport' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Mail\Smtp\SmtpTransport;

                #[Preference(replaces: SmtpTransport::class)]
                class BounceTransport extends SmtpTransport
                {
                    public function mailFrom(
                        string $address,
                    ): void {
                        parent::mailFrom('bounce@example.com');
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $socket = Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 OK",
            '250 OK',
            '250 OK',
            '354 Go ahead',
            '250 Queued',
        ]);
        $this->app->container->instance(SocketInterface::class, $socket);

        $this->app->container->get(MailerInterface::class)->send(
            Message::create()
                ->from('sender@example.com')
                ->to('rcpt@example.com')
                ->subject('Hello')
                ->text('Body'),
        );

        expect($socket->written)->toContain("MAIL FROM:<bounce@example.com>\r\n");
    });

    it('uses mail.from over SMTP when a message has no sender', function (): void {
        $project = smtpPreferenceProject([]);
        file_put_contents(
            $project['base'] . '/config/mail.php',
            "<?php\n\nreturn [\n"
            . "    'from' => ['address' => 'shop@example.com', 'name' => 'The Shop'],\n"
            . "    'smtp' => ['host' => 'smtp.example.com', 'encryption' => 'none'],\n"
            . "];\n",
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $socket = Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 OK",
            '250 OK',
            '250 OK',
            '354 Go ahead',
            '250 Queued',
        ]);
        $this->app->container->instance(SocketInterface::class, $socket);

        $this->app->container->get(MailerInterface::class)->send(
            Message::create()
                ->to('rcpt@example.com')
                ->subject('Hello')
                ->text('Body'),
        );

        expect($socket->written)->toContain("MAIL FROM:<shop@example.com>\r\n");
    });

    it('gives a directly resolved SmtpMailer a connected transport', function (): void {
        $project = smtpPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $socket = Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 OK",
        ]);
        $this->app->container->instance(SocketInterface::class, $socket);

        $this->app->container->get(SmtpMailer::class);

        expect($socket->connected)->toBeTrue()
            ->and($socket->written)->toContain('EHLO ' . gethostname() . "\r\n");
    });

    it('connects when the mailer is resolved, not when the app boots', function (): void {
        $socketClass = CountingMockSocket::class;
        $project = smtpPreferenceProject([], <<<PHP
            <?php

            declare(strict_types=1);

            use Marko\Mail\Smtp\SocketInterface;

            return [
                'bindings' => [
                    SocketInterface::class => '$socketClass',
                ],
            ];
            PHP);
        CountingMockSocket::$connections = 0;
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $afterBoot = CountingMockSocket::$connections;

        $this->app->container->get(MailerInterface::class);

        expect($afterBoot)->toBe(0)
            ->and(CountingMockSocket::$connections)->toBe(1);
    });
});

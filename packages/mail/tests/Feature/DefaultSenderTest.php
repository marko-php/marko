<?php

declare(strict_types=1);

namespace Marko\Mail\Tests\Feature;

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Mail\Command\TestCommand;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exceptions\MessageException;
use Marko\Mail\Message;

const DEFAULT_SENDER_PACKAGES = [
    'core',
    'config',
    'clock',
    'log',
    'log-file',
    'mail',
    'mail-log',
];

const DEFAULT_SENDER_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
    'MAIL_FROM_ADDRESS',
    'MAIL_FROM_NAME',
];

/**
 * Build a temporary project whose vendor/marko/* link to this monorepo, with an empty app directory.
 *
 * @param array<string, mixed>|null $from Written as the "from" key of the project's config/mail.php
 */
function defaultSenderProject(
    ?array $from = null,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-default-sender-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (DEFAULT_SENDER_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    if ($from !== null) {
        file_put_contents(
            "$base/config/mail.php",
            '<?php return ' . var_export(['from' => $from], true) . ';',
        );
    }

    return $base;
}

/**
 * Delete a project built by defaultSenderProject(). Symlinks are unlinked, never followed.
 */
function defaultSenderCleanup(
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
            defaultSenderCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Everything the project's log files hold, or an empty string when nothing was logged.
 */
function defaultSenderLogs(
    string $base,
): string {
    $contents = '';

    foreach (glob("$base/storage/logs/*") ?: [] as $file) {
        $contents .= (string) file_get_contents($file);
    }

    return $contents;
}

/**
 * Add an app module whose SupportSenderPlugin gives a message with no sender the support address.
 *
 * @return string The namespace of the module
 */
function defaultSenderSupportModule(
    string $base,
): string {
    $namespace = 'DefaultSender' . bin2hex(random_bytes(6));

    mkdir("$base/app/shop/src", 0755, true);
    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents(
        "$base/app/shop/src/SupportSenderPlugin.php",
        <<<CLASS
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\Core\Attributes\Before;
            use Marko\Core\Attributes\Plugin;
            use Marko\Mail\Contracts\MailerInterface;
            use Marko\Mail\Message;

            #[Plugin(target: MailerInterface::class)]
            class SupportSenderPlugin
            {
                #[Before(method: 'send')]
                public function chooseSender(
                    Message \$message,
                ): null {
                    if (\$message->from === null) {
                        \$message->from('support@example.com', 'Support');
                    }

                    return null;
                }
            }
            CLASS,
    );

    return $namespace;
}

/**
 * Boot the project and return the mailer the container builds, with its plugins.
 *
 * @param array<string, mixed>|null $from
 * @param (callable(string): void)|null $prepare Called with the project path before it boots
 */
function defaultSenderBoot(
    object $test,
    ?array $from = null,
    ?callable $prepare = null,
): MailerInterface {
    $test->base = defaultSenderProject($from);

    if ($prepare !== null) {
        $prepare($test->base);
    }

    $test->app = Application::boot($test->base);

    return $test->app->container->get(MailerInterface::class);
}

beforeEach(function (): void {
    $this->base = null;
    $this->app = null;
    $this->savedEnv = [];

    foreach (DEFAULT_SENDER_ENV_KEYS as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    // marko/mail-log refuses to boot in production.
    $_ENV['MARKO_ENV'] = 'development';
    putenv('MARKO_ENV=development');
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->base !== null) {
        defaultSenderCleanup($this->base);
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

it('uses mail.from when a message has no sender', function (): void {
    $mailer = defaultSenderBoot($this, ['address' => 'shop@example.com', 'name' => 'The Shop']);
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    expect(defaultSenderLogs($this->base))->toContain('"from":"shop@example.com"')
        ->and($message->from?->name)->toBe('The Shop');
});

it('keeps an explicit sender', function (): void {
    $mailer = defaultSenderBoot($this, ['address' => 'shop@example.com', 'name' => 'The Shop']);
    $message = Message::create()
        ->from('explicit@example.com')
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    expect(defaultSenderLogs($this->base))->toContain('"from":"explicit@example.com"')
        ->not->toContain('shop@example.com')
        ->and($message->from?->name)->toBeNull();
});

it('throws MessageException when no sender is set or configured', function (): void {
    $mailer = defaultSenderBoot($this);
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    try {
        $mailer->send($message);
        $thrown = null;
    } catch (MessageException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(MessageException::class)
        ->and($thrown?->getMessage())->toContain('No sender specified')
        ->and($thrown?->getSuggestion())->toContain('from()')
        ->toContain('MAIL_FROM_ADDRESS')
        ->and(defaultSenderLogs($this->base))->not->toContain('Email sent');
});

it('reads the default sender from MAIL_FROM_ADDRESS and MAIL_FROM_NAME', function (): void {
    $_ENV['MAIL_FROM_ADDRESS'] = 'env@example.com';
    putenv('MAIL_FROM_ADDRESS=env@example.com');
    $_ENV['MAIL_FROM_NAME'] = 'Env Sender';
    putenv('MAIL_FROM_NAME=Env Sender');
    $mailer = defaultSenderBoot($this);
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    expect(defaultSenderLogs($this->base))->toContain('"from":"env@example.com"')
        ->and($message->from?->name)->toBe('Env Sender');
});

it('sends without a name when mail.from.name is empty', function (): void {
    $mailer = defaultSenderBoot($this, ['address' => 'shop@example.com', 'name' => '']);
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    expect(defaultSenderLogs($this->base))->toContain('"from":"shop@example.com"')
        ->and($message->from?->name)->toBeNull();
});

it('does not touch sendRaw() when no sender is configured', function (): void {
    $mailer = defaultSenderBoot($this);

    expect($mailer->sendRaw('alice@example.com', "Subject: Raw\r\n\r\nBody"))->toBeTrue()
        ->and(defaultSenderLogs($this->base))->toContain('Raw email sent');
});

it('sends mail:test from mail.from', function (): void {
    defaultSenderBoot($this, ['address' => 'shop@example.com', 'name' => 'The Shop']);
    $stream = fopen('php://memory', 'r+');

    $result = $this->app->container->get(TestCommand::class)->execute(
        new Input(['marko', 'mail:test', 'alice@example.com']),
        new Output($stream),
    );

    expect($result)->toBe(0)
        ->and(defaultSenderLogs($this->base))->toContain('"from":"shop@example.com"');
});

it('fails mail:test with a MessageException when no sender is configured', function (): void {
    defaultSenderBoot($this);
    $stream = fopen('php://memory', 'r+');
    $command = $this->app->container->get(TestCommand::class);

    try {
        $command->execute(
            new Input(['marko', 'mail:test', 'alice@example.com']),
            new Output($stream),
        );
        $thrown = null;
    } catch (MessageException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(MessageException::class)
        ->and($thrown?->getMessage())->toContain('No sender specified')
        ->and(defaultSenderLogs($this->base))->not->toContain('Email sent');
});

it('lets an app plugin with no list choose the sender before the default applies', function (): void {
    $mailer = defaultSenderBoot(
        $this,
        ['address' => 'shop@example.com', 'name' => 'The Shop'],
        defaultSenderSupportModule(?),
    );
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    expect(defaultSenderLogs($this->base))->toContain('"from":"support@example.com"')
        ->not->toContain('shop@example.com')
        ->and($message->from?->name)->toBe('Support');
});

it('runs DefaultSenderPlugin at the marker when an app list on send does not name it', function (): void {
    $mailer = defaultSenderBoot(
        $this,
        ['address' => 'shop@example.com', 'name' => 'The Shop'],
        function (string $base): void {
            $namespace = defaultSenderSupportModule($base);
            file_put_contents("$base/app/shop/module.php", <<<MODULE
                <?php

                declare(strict_types=1);

                return ['plugins' => [\\Marko\\Mail\\Contracts\\MailerInterface::class => ['send' => ['before' => [
                    \\Marko\\Core\\Plugin\\OtherPlugins::class,
                    \\$namespace\\SupportSenderPlugin::class,
                ]]]]];
                MODULE);
        },
    );
    $message = Message::create()
        ->to('alice@example.com')
        ->subject('Hello')
        ->text('Body');

    $mailer->send($message);

    // The default is applied first, so the app plugin finds a sender and leaves it
    expect(defaultSenderLogs($this->base))->toContain('"from":"shop@example.com"')
        ->not->toContain('support@example.com');
});

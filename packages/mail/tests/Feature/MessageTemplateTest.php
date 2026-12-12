<?php

declare(strict_types=1);

namespace Marko\Mail\Tests\Feature;

use Marko\Core\Application;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;
use Marko\View\Exceptions\NoDriverException;

const MESSAGE_TEMPLATE_PACKAGES = [
    'core',
    'config',
    'clock',
    'log',
    'log-file',
    'mail',
    'mail-log',
    'routing',
    'view',
    'view-latte',
];

/**
 * Build a temporary project whose vendor/marko/* link to this monorepo, with an app module
 * "shop" holding two Latte templates, and boot it through the real module.php files.
 *
 * @param array<string> $packages Package directory names to link
 */
function messageTemplateProject(
    array $packages = MESSAGE_TEMPLATE_PACKAGES,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-message-template-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/resources/views/emails", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode(['name' => 'app/shop', 'extra' => ['marko' => ['module' => true]]], JSON_THROW_ON_ERROR),
    );
    file_put_contents("$base/app/shop/resources/views/emails/thanks.latte", "<p>Thank you</p>\n");
    file_put_contents("$base/app/shop/resources/views/emails/order.latte", "<p>Order {\$id}</p>\n");

    return $base;
}

/**
 * Delete a project built by messageTemplateProject(). Symlinks are unlinked, never followed.
 */
function messageTemplateCleanup(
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
            messageTemplateCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Everything the project's log files hold, or an empty string when nothing was logged.
 */
function messageTemplateLogs(
    string $base,
): string {
    $contents = '';

    foreach (glob("$base/storage/logs/*") ?: [] as $file) {
        $contents .= (string) file_get_contents($file);
    }

    return $contents;
}

/**
 * @param array<string> $packages
 */
function messageTemplateBoot(
    object $test,
    array $packages = MESSAGE_TEMPLATE_PACKAGES,
): MailerInterface {
    $test->base = messageTemplateProject($packages);
    $test->app = Application::boot($test->base);

    return $test->app->container->get(MailerInterface::class);
}

beforeEach(function (): void {
    $this->base = null;
    $this->app = null;
    $this->savedEnv = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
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
        messageTemplateCleanup($this->base);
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

it('renders the message template to html before the driver sends it', function (): void {
    $mailer = messageTemplateBoot($this);
    $message = Message::create()
        ->from('shop@example.com')
        ->to('alice@example.com')
        ->subject('Thanks')
        ->view('shop::emails/thanks');

    $mailer->send($message);

    expect($message->html)->toBe("<p>Thank you</p>\n")
        ->and(messageTemplateLogs($this->base))->toContain('"has_html":true');
});

it('passes the with() data to the template', function (): void {
    $mailer = messageTemplateBoot($this);
    $message = Message::create()
        ->from('shop@example.com')
        ->to('alice@example.com')
        ->subject('Order')
        ->view('shop::emails/order')
        ->with(['id' => 'A-1042']);

    $mailer->send($message);

    expect($message->html)->toBe("<p>Order A-1042</p>\n");
});

it('keeps the text body set on a template message', function (): void {
    $mailer = messageTemplateBoot($this);
    $message = Message::create()
        ->from('shop@example.com')
        ->to('alice@example.com')
        ->subject('Thanks')
        ->text('Thank you in plain text')
        ->view('shop::emails/thanks');

    $mailer->send($message);
    $logs = messageTemplateLogs($this->base);

    expect($message->text)->toBe('Thank you in plain text')
        ->and($message->html)->toBe("<p>Thank you</p>\n")
        ->and($logs)->toContain('"has_html":true')
        ->toContain('"has_text":true');
});

it('replaces html() with the rendered template', function (): void {
    $mailer = messageTemplateBoot($this);
    $message = Message::create()
        ->from('shop@example.com')
        ->to('alice@example.com')
        ->subject('Thanks')
        ->html('<p>Old body</p>')
        ->view('shop::emails/thanks');

    $mailer->send($message);
    $logs = messageTemplateLogs($this->base);

    expect($logs)->toContain('Email body (html)')
        ->toContain('Thank you')
        ->not->toContain('Old body');
});

it('lets the view NoDriverException through when marko/view has no engine', function (): void {
    $mailer = messageTemplateBoot($this, array_diff(MESSAGE_TEMPLATE_PACKAGES, ['view-latte']));
    $message = Message::create()
        ->from('shop@example.com')
        ->to('alice@example.com')
        ->subject('Thanks')
        ->view('shop::emails/thanks');

    expect(fn () => $mailer->send($message))->toThrow(NoDriverException::class)
        ->and(messageTemplateLogs($this->base))->not->toContain('Email sent');
});

it('does not touch sendRaw()', function (): void {
    $mailer = messageTemplateBoot($this, array_diff(MESSAGE_TEMPLATE_PACKAGES, ['view-latte']));

    expect($mailer->sendRaw('alice@example.com', "Subject: Raw\r\n\r\nBody"))->toBeTrue()
        ->and(messageTemplateLogs($this->base))->toContain('Raw email sent');
});

<?php

declare(strict_types=1);

use Marko\Mail\Config\MailConfig;
use Marko\Mail\Exceptions\MailException;
use Marko\Testing\Fake\FakeConfigRepository;

test('MailConfig loads from address', function (): void {
    $config = new MailConfig(new FakeConfigRepository([
        'mail.from.address' => 'hello@example.com',
    ]));

    expect($config->fromAddress())->toBe('hello@example.com');
});

test('MailConfig loads from name', function (): void {
    $config = new MailConfig(new FakeConfigRepository([
        'mail.from.name' => 'Marko Application',
    ]));

    expect($config->fromName())->toBe('Marko Application');
});

test('MailConfig provides driver-specific config', function (): void {
    $smtpConfig = [
        'host' => 'localhost',
        'port' => 587,
        'encryption' => 'tls',
    ];
    $config = new MailConfig(new FakeConfigRepository([
        'mail.smtp' => $smtpConfig,
    ]));

    expect($config->driverConfig('smtp'))->toBe($smtpConfig);
});

test('MailConfig throws on missing config file', function (): void {
    $config = new MailConfig(new FakeConfigRepository());

    expect(fn () => $config->ensureConfigExists())
        ->toThrow(MailException::class, 'Mail configuration file not found.');
});

test('provides default configuration file', function (): void {
    $configPath = dirname(__DIR__, 3) . '/config/mail.php';

    expect(file_exists($configPath))->toBeTrue()
        ->and(is_array(require $configPath))->toBeTrue();
});

test('it reads from address from config without fallback', function (): void {
    $config = new MailConfig(new FakeConfigRepository([
        'mail.from.address' => 'test@example.org',
    ]));

    expect($config->fromAddress())->toBe('test@example.org');
});

test('it reads from name from config without fallback', function (): void {
    $config = new MailConfig(new FakeConfigRepository([
        'mail.from.name' => 'Test Sender',
    ]));

    expect($config->fromName())->toBe('Test Sender');
});

it('ships a mail config file without a driver key', function (): void {
    $configPath = dirname(__DIR__, 3) . '/config/mail.php';
    $saved = [];

    foreach (['MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME'] as $key) {
        $saved[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    try {
        $config = require $configPath;
    } finally {
        foreach ($saved as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    }

    expect($config)->toBeArray()
        ->not->toHaveKey('driver')
        ->toHaveKey('from')
        ->and($config['from'])->toBeArray()
        ->toHaveKey('address')
        ->toHaveKey('name')
        ->and($config['from']['address'])->toBe('')
        ->and($config['from']['name'])->toBe('Marko Application');
});

it('reads the sender and the smtp settings from a mail config without a driver', function (): void {
    $smtpConfig = [
        'host' => 'smtp.example.com',
        'port' => 587,
    ];
    $config = new MailConfig(new FakeConfigRepository([
        'mail' => true,
        'mail.from.address' => 'hello@example.com',
        'mail.from.name' => 'Hello',
        'mail.smtp' => $smtpConfig,
    ]));

    $config->ensureConfigExists();

    expect($config->fromAddress())->toBe('hello@example.com')
        ->and($config->fromName())->toBe('Hello')
        ->and($config->driverConfig('smtp'))->toBe($smtpConfig);
});

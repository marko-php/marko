<?php

declare(strict_types=1);

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Mail\Config\MailConfig;
use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Smtp\SmtpConfig;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

it('extracts host from mail config', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'login'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->host())->toBe('smtp.example.com');
});

it('extracts port from mail config', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 465, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'login'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->port())->toBe(465);
});

it('extracts encryption setting', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'ssl', 'timeout' => 30, 'auth_mode' => 'login'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->encryption())->toBe('ssl');
});

it('extracts username and password', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => [
            'host' => 'localhost',
            'port' => 587,
            'encryption' => 'tls',
            'timeout' => 30,
            'auth_mode' => 'login',
            'username' => 'user@example.com',
            'password' => 'secret123',
        ],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->username())->toBe('user@example.com')
        ->and($smtpConfig->password())->toBe('secret123');
});

it('returns the configured smtp timeout seconds as a Duration', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 60, 'auth_mode' => 'login'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->timeout())
        ->toBeInstanceOf(Duration::class)
        ->and($smtpConfig->timeout()->seconds)->toBe(60);
});

it('throws InvalidDurationException naming the config key when the smtp timeout is negative', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => -5, 'auth_mode' => 'login'],
    ]);

    $smtpConfig = new SmtpConfig(new MailConfig($configRepo));

    expect(fn () => $smtpConfig->timeout())
        ->toThrow(InvalidDurationException::class, 'mail.smtp.timeout');
});

it('extracts auth_mode setting', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'plain'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->authMode())->toBe('plain');
});

it('returns null username and password when absent from config', function (): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'login'],
    ]);

    $mailConfig = new MailConfig($configRepo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->username())->toBeNull()
        ->and($smtpConfig->password())->toBeNull();
});

it(
    'throws a loud exception (no hardcoded fallback) when a required SmtpConfig key (host/port/encryption/timeout/auth_mode) is missing',
    function (string $missingKey): void {
        $requiredKeys = ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'login'];
        unset($requiredKeys[$missingKey]);

        $configRepo = new FakeConfigRepository(['mail.smtp' => $requiredKeys]);
        $mailConfig = new MailConfig($configRepo);
        $smtpConfig = new SmtpConfig($mailConfig);

        // Access the getter to trigger the exception
        match ($missingKey) {
            'host' => $smtpConfig->host(),
            'port' => $smtpConfig->port(),
            'encryption' => $smtpConfig->encryption(),
            'timeout' => $smtpConfig->timeout(),
            'auth_mode' => $smtpConfig->authMode(),
        };
    },
)->throws(MailException::class)
    ->with(['host', 'port', 'encryption', 'timeout', 'auth_mode']);

it('uses FakeConfigRepository in SmtpConfigTest', function (): void {
    $repo = new FakeConfigRepository(
        ['mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => 'login']],
    );
    $mailConfig = new MailConfig($repo);
    $smtpConfig = new SmtpConfig($mailConfig);

    expect($smtpConfig->host())->toBe('localhost');
});

it(
    'rejects an encryption value outside ssl, tls and none with a MailException naming the value and the allowed values',
    function (mixed $encryption, string $rendered): void {
        $configRepo = new FakeConfigRepository([
            'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => $encryption, 'timeout' => 30, 'auth_mode' => 'login'],
        ]);
        $smtpConfig = new SmtpConfig(new MailConfig($configRepo));

        try {
            $smtpConfig->encryption();
            $exception = null;
        } catch (MailException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(MailException::class)
            ->and($exception->getMessage() . ' ' . $exception->getContext())
            ->toContain($rendered)
            ->toContain('ssl')
            ->toContain('tls')
            ->toContain('none')
            ->and($exception->getSuggestion())->toContain('none');
    },
)->with([
    'mixed case unknown' => ['StartTLS', "'StartTLS'"],
    'uppercase unknown' => ['SMTPS', "'SMTPS'"],
    'starttls' => ['starttls', "'starttls'"],
    'smtps' => ['smtps', "'smtps'"],
    'empty string' => ['', "''"],
    'null' => [null, 'null'],
    'true' => [true, 'true'],
]);

it(
    'rejects an unknown SMTP auth mode with a MailException naming the allowed modes',
    function (mixed $authMode): void {
        $configRepo = new FakeConfigRepository([
            'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => $authMode],
        ]);
        $smtpConfig = new SmtpConfig(new MailConfig($configRepo));

        try {
            $smtpConfig->authMode();
            $exception = null;
        } catch (MailException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(MailException::class)
            ->and($exception->getContext())
            ->toContain('login')
            ->toContain('plain');
    },
)->with([
    'cram-md5' => ['cram-md5'],
    'empty string' => [''],
    'null' => [null],
    'true' => [true],
]);

it('accepts login and plain auth modes in any case', function (string $authMode): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => 'tls', 'timeout' => 30, 'auth_mode' => $authMode],
    ]);

    expect((new SmtpConfig(new MailConfig($configRepo)))->authMode())->toBe($authMode);
})->with(['login', 'plain', 'LOGIN', 'Plain']);

it('accepts an encryption setting in upper case', function (string $encryption, string $expected): void {
    $configRepo = new FakeConfigRepository([
        'mail.smtp' => ['host' => 'localhost', 'port' => 587, 'encryption' => $encryption, 'timeout' => 30, 'auth_mode' => 'login'],
    ]);

    expect((new SmtpConfig(new MailConfig($configRepo)))->encryption())->toBe($expected);
})->with([
    'TLS' => ['TLS', 'tls'],
    'Tls' => ['Tls', 'tls'],
    'SSL' => ['SSL', 'ssl'],
    'NONE' => ['NONE', 'none'],
]);

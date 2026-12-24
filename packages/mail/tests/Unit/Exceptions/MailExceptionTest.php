<?php

declare(strict_types=1);

use Marko\Core\Exceptions\MarkoException;
use Marko\Mail\Address;
use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Message;

it('lets a catch of MailException handle an invalid address', function () {
    $caught = null;

    try {
        new Address('not-an-address');
    } catch (MailException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(MailException::class);
});

it('lets a catch of MailException handle a missing attachment', function () {
    $caught = null;

    try {
        Message::create()->attach('/nonexistent/path/to/file.pdf');
    } catch (MailException $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(MailException::class);
});

test('MailException::noDriverInstalled() method is removed', function () {
    expect(method_exists(MailException::class, 'noDriverInstalled'))->toBeFalse();
});

test('MailException has invalidSmtpValue factory method rendering any value safely', function () {
    $exception = MailException::invalidSmtpValue(key: 'encryption', value: null, allowed: ['ssl', 'tls', 'none']);

    expect($exception)
        ->toBeInstanceOf(MailException::class)
        ->getMessage()->toBe("Invalid SMTP configuration value null for 'encryption'.")
        ->getContext()->toBe("The 'mail.smtp.encryption' config key must be one of: 'ssl', 'tls', 'none'")
        ->getSuggestion()->toBe(
            "Set 'encryption' in the smtp section of config/mail.php to one of: 'ssl', 'tls', 'none'.",
        );
});

test('MailException has configFileNotFound factory method', function () {
    $exception = MailException::configFileNotFound('/path/to/config/mail.php');

    expect($exception)
        ->toBeInstanceOf(MailException::class)
        ->toBeInstanceOf(MarkoException::class)
        ->getMessage()->toBe('Mail configuration file not found.')
        ->getContext()->toBe('Expected configuration file at: /path/to/config/mail.php')
        ->getSuggestion()->toBe('Create a mail.php configuration file or publish the default config.');
});

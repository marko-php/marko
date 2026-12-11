<?php

declare(strict_types=1);

use Marko\Core\Exceptions\MarkoException;
use Marko\Mail\Exception\MailException;

test('MailException::noDriverInstalled() method is removed', function (): void {
    expect(method_exists(MailException::class, 'noDriverInstalled'))->toBeFalse();
});

test('MailException has invalidSmtpValue factory method rendering any value safely', function (): void {
    $exception = MailException::invalidSmtpValue('encryption', null, ['ssl', 'tls', 'none']);

    expect($exception)
        ->toBeInstanceOf(MailException::class)
        ->getMessage()->toBe("Invalid SMTP configuration value null for 'encryption'.")
        ->getContext()->toBe("The 'mail.smtp.encryption' config key must be one of: 'ssl', 'tls', 'none'")
        ->getSuggestion()->toBe(
            "Set 'encryption' in the smtp section of config/mail.php to one of: 'ssl', 'tls', 'none'.",
        );
});

test('MailException has configFileNotFound factory method', function (): void {
    $exception = MailException::configFileNotFound('/path/to/config/mail.php');

    expect($exception)
        ->toBeInstanceOf(MailException::class)
        ->toBeInstanceOf(MarkoException::class)
        ->getMessage()->toBe('Mail configuration file not found.')
        ->getContext()->toBe('Expected configuration file at: /path/to/config/mail.php')
        ->getSuggestion()->toBe('Create a mail.php configuration file or publish the default config.');
});

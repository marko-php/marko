<?php

declare(strict_types=1);

use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Exceptions\MessageException;

test('MessageException has invalidEmailAddress factory method', function () {
    $exception = MessageException::invalidEmailAddress('not-an-email');

    expect($exception)
        ->toBeInstanceOf(MessageException::class)
        ->toBeInstanceOf(MailException::class)
        ->getMessage()->toBe("Invalid email address: 'not-an-email'")
        ->getContext()->toBe("While validating email address 'not-an-email'")
        ->getSuggestion()->toBe('Provide a valid email address in the format user@domain.com');
});

test('MessageException has attachmentNotFound factory method', function () {
    $exception = MessageException::attachmentNotFound('/path/to/missing/file.pdf');

    expect($exception)
        ->toBeInstanceOf(MessageException::class)
        ->getMessage()->toBe("Attachment file not found: '/path/to/missing/file.pdf'")
        ->getContext()->toBe('Attempted to attach file: /path/to/missing/file.pdf')
        ->getSuggestion()->toBe('Verify the file path exists and is readable.');
});

test('MessageException has noRecipients factory method', function () {
    $exception = MessageException::noRecipients();

    expect($exception)
        ->toBeInstanceOf(MessageException::class)
        ->getMessage()->toBe('No recipients specified.')
        ->getContext()->toBe('Message has no To, Cc, or Bcc recipients.')
        ->getSuggestion()->toBe('Add at least one recipient using to(), cc(), or bcc().');
});

<?php

declare(strict_types=1);

use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Exceptions\TransportException;
use Time\Duration;

test('TransportException has connectionFailed factory method', function () {
    $exception = TransportException::connectionFailed(host: 'smtp.example.com', port: 587);

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->toBeInstanceOf(MailException::class)
        ->getMessage()->toBe('Failed to connect to mail server.')
        ->getContext()->toBe('Could not establish connection to smtp.example.com:587')
        ->getSuggestion()->toBe('Verify the server address and port are correct and the server is reachable.');
});

test('TransportException has tlsFailed factory method', function () {
    $exception = TransportException::tlsFailed('smtp.example.com');

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('TLS negotiation failed.')
        ->getContext()->toBe('Could not establish secure connection to smtp.example.com')
        ->getSuggestion()->toBe('Check server TLS configuration or try disabling TLS verification for testing.');
});

test('TransportException has authenticationFailed factory method', function () {
    $exception = TransportException::authenticationFailed('user@example.com');

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('SMTP authentication failed.')
        ->getContext()->toBe('Failed to authenticate as user@example.com')
        ->getSuggestion()->toBe('Verify your username and password are correct.');
});

test('TransportException has unexpectedResponse factory method', function () {
    $exception = TransportException::unexpectedResponse(code: 550, response: '5.1.1 Mailbox not found');

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('Unexpected SMTP response.')
        ->getContext()->toBe('Server responded with code 550: 5.1.1 Mailbox not found')
        ->getSuggestion()->toBe('Check the recipient address and server error message for details.');
});

test('TransportException connectionFailed appends the reason to the context', function () {
    $exception = TransportException::connectionFailed(
        host: 'smtp.example.com',
        port: 587,
        reason: 'Connection refused',
    );

    expect($exception->getContext())
        ->toBe('Could not establish connection to smtp.example.com:587 (Connection refused)');
});

test('TransportException has unknownAuthMode factory method', function () {
    $exception = TransportException::unknownAuthMode('cram-md5');

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe("Unknown SMTP auth mode 'cram-md5'.")
        ->getContext()->toBe('Refusing to continue without authenticating')
        ->getSuggestion()->toBe('Use login or plain as the SMTP auth mode.');
});

test('TransportException tlsFailed appends the reason to the context', function () {
    $exception = TransportException::tlsFailed(host: 'smtp.example.com', reason: 'SSL routines::wrong version number');

    expect($exception->getContext())
        ->toBe('Could not establish secure connection to smtp.example.com (SSL routines::wrong version number)');
});

test('TransportException replyTooLong names the host and the limit', function () {
    $exception = TransportException::replyTooLong(host: 'smtp.example.com', limit: 1000);

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('Mail server reply line is too long.')
        ->getContext()->toBe('smtp.example.com sent a reply line longer than 1000 bytes')
        ->getSuggestion()->toBeString();
});

test('TransportException tooManyReplyLines names the host and the limit', function () {
    $exception = TransportException::tooManyReplyLines(host: 'smtp.example.com', limit: 100);

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('Mail server reply has too many lines.')
        ->getContext()->toBe('smtp.example.com sent more than 100 lines in a single reply')
        ->getSuggestion()->toBeString();
});

it('names the timeout in seconds when a read times out', function () {
    $exception = TransportException::readTimedOut(host: 'smtp.example.com', timeout: Duration::fromSeconds(5));

    expect($exception)
        ->toBeInstanceOf(TransportException::class)
        ->getMessage()->toBe('Timed out waiting for the mail server to reply.')
        ->getContext()->toBe('No complete reply from smtp.example.com within 5 seconds')
        ->getSuggestion()->toContain('timeout');
});

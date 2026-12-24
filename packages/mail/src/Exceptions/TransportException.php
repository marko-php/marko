<?php

declare(strict_types=1);

namespace Marko\Mail\Exceptions;

use Marko\Core\Time\Durations;
use Time\Duration;

class TransportException extends MailException
{
    public static function connectionFailed(
        string $host,
        int $port,
        ?string $reason = null,
    ): self {
        return new self(
            message: 'Failed to connect to mail server.',
            context: self::withReason(context: "Could not establish connection to $host:$port", reason: $reason),
            suggestion: 'Verify the server address and port are correct and the server is reachable.',
        );
    }

    public static function tlsFailed(
        string $host,
        ?string $reason = null,
    ): self {
        return new self(
            message: 'TLS negotiation failed.',
            context: self::withReason(context: "Could not establish secure connection to $host", reason: $reason),
            suggestion: 'Check server TLS configuration or try disabling TLS verification for testing.',
        );
    }

    public static function readTimedOut(
        string $host,
        Duration $timeout,
    ): self {
        $described = Durations::describe($timeout);

        return new self(
            message: 'Timed out waiting for the mail server to reply.',
            context: "No complete reply from $host within $described",
            suggestion: 'Check that the server is reachable, or raise mail.smtp.timeout if it is slow to answer.',
        );
    }

    public static function replyTooLong(
        string $host,
        int $limit,
    ): self {
        return new self(
            message: 'Mail server reply line is too long.',
            context: "$host sent a reply line longer than $limit bytes",
            suggestion: 'Check that the host and port point at a real SMTP server.',
        );
    }

    public static function tooManyReplyLines(
        string $host,
        int $limit,
    ): self {
        return new self(
            message: 'Mail server reply has too many lines.',
            context: "$host sent more than $limit lines in a single reply",
            suggestion: 'Check that the host and port point at a real SMTP server.',
        );
    }

    private static function withReason(
        string $context,
        ?string $reason,
    ): string {
        return ($reason === null || $reason === '')
            ? $context
            : "$context ($reason)";
    }

    public static function authenticationFailed(
        string $username,
    ): self {
        return new self(
            message: 'SMTP authentication failed.',
            context: "Failed to authenticate as $username",
            suggestion: 'Verify your username and password are correct.',
        );
    }

    public static function unexpectedResponse(
        int $code,
        string $response,
    ): self {
        return new self(
            message: 'Unexpected SMTP response.',
            context: "Server responded with code $code: $response",
            suggestion: 'Check the recipient address and server error message for details.',
        );
    }

    public static function unknownAuthMode(
        string $mode,
    ): self {
        return new self(
            message: "Unknown SMTP auth mode '$mode'.",
            context: 'Refusing to continue without authenticating',
            suggestion: 'Use login or plain as the SMTP auth mode.',
        );
    }

    public static function commandInjection(
        string $command,
        string $address,
    ): self {
        $safe = addcslashes($address, "\r\n\0");

        return new self(
            message: "SMTP command injection attempt detected in $command address.",
            context: "The $command address '$safe' contains CR, LF or NUL characters",
            suggestion: 'Pass a single validated email address, for example by constructing a Marko\\Mail\\Address first',
        );
    }
}

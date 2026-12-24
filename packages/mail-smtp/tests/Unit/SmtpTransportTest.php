<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp\Tests\Unit;

use Marko\Mail\Exceptions\TransportException;
use Marko\Mail\Smtp\SmtpTransport;
use Marko\Mail\Smtp\SocketInterface;
use SensitiveParameterValue;
use Time\Duration;

test('SmtpTransport connects to server', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    expect($socket->connected)->toBeTrue();
});

it('passes the timeout Duration from the transport to the socket', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587, null, Duration::fromSeconds(12));

    expect($socket->timeout)->toEqual(Duration::fromSeconds(12));
});

test('SmtpTransport throws on connection failure', function (): void {
    $socket = createFailingSocket();

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
})->throws(TransportException::class);

test('SmtpTransport sends EHLO command', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250-SIZE 52428800\r\n250-STARTTLS\r\n250 AUTH LOGIN PLAIN",
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $capabilities = $transport->ehlo('client.example.com');

    expect($socket->written)->toContain("EHLO client.example.com\r\n")
        ->and($capabilities)->toContain('SIZE 52428800')
        ->and($capabilities)->toContain('STARTTLS')
        ->and($capabilities)->toContain('AUTH LOGIN PLAIN');
});

test('SmtpTransport handles STARTTLS', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '220 Ready to start TLS',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->startTls();

    expect($socket->written)->toContain("STARTTLS\r\n")
        ->and($socket->tlsEnabled)->toBeTrue();
});

test('SmtpTransport throws on TLS failure', function (): void {
    $socket = createMockSocket(
        [
            '220 smtp.example.com ESMTP ready',
            '220 Ready to start TLS',
        ],
        false,
    );

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->startTls();
})->throws(TransportException::class);

test('SmtpTransport authenticates with LOGIN', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '334 VXNlcm5hbWU6', // Base64 "Username:"
        '334 UGFzc3dvcmQ6', // Base64 "Password:"
        '235 Authentication successful',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->authenticate('user@example.com', 'secret');

    $written = $socket->written;
    expect($written)->toContain("AUTH LOGIN\r\n")
        ->and($written)->toContain(base64_encode('user@example.com') . "\r\n")
        ->and($written)->toContain(base64_encode('secret') . "\r\n");
});

test('SmtpTransport authenticates with PLAIN', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '235 Authentication successful',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->authenticate('user@example.com', 'secret', 'PLAIN');

    $written = $socket->written;
    $expectedCredentials = base64_encode("\0user@example.com\0secret");
    expect($written)->toContain("AUTH PLAIN $expectedCredentials\r\n");
});

test('SmtpTransport throws on auth failure', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '535 Authentication failed',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->authenticate('user@example.com', 'wrongpassword', 'PLAIN');
})->throws(TransportException::class);

test('it hides the SMTP password in the trace of a failed authentication', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '334 VXNlcm5hbWU6',
        '535 Authentication failed',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $previous = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        $transport->authenticate('user@example.com', 'repro-secret-pw');
        $caught = null;
    } catch (TransportException $caught) {
    } finally {
        ini_set('zend.exception_ignore_args', $previous);
    }

    $frames = array_filter(
        $caught?->getTrace() ?? [],
        fn (array $frame): bool => in_array($frame['function'] ?? null, ['authenticate', 'authenticateLogin'], true),
    );

    expect($caught)->toBeInstanceOf(TransportException::class)
        ->and($frames)->toHaveCount(2);

    foreach ($frames as $frame) {
        expect($frame['args'][0])->toBe('user@example.com')
            ->and($frame['args'][1])->toBeInstanceOf(SensitiveParameterValue::class);
    }
});

test('SmtpTransport sends MAIL FROM command', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->mailFrom('sender@example.com');

    expect($socket->written)->toContain("MAIL FROM:<sender@example.com>\r\n");
});

test('SmtpTransport sends RCPT TO command', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->rcptTo('recipient@example.com');

    expect($socket->written)->toContain("RCPT TO:<recipient@example.com>\r\n");
});

test('SmtpTransport sends DATA command', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("Subject: Test\r\n\r\nHello World");

    $written = $socket->written;
    expect($written)->toContain("DATA\r\n")
        ->and($written)->toContain("Subject: Test\r\n\r\nHello World\r\n.\r\n");
});

test('SmtpTransport handles unexpected response codes', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '550 User not found',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->rcptTo('invalid@example.com');
})->throws(TransportException::class);

test('SmtpTransport handles multi-line responses', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-mail.example.com Hello\r\n250-SIZE 52428800\r\n250-8BITMIME\r\n250 HELP",
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $capabilities = $transport->ehlo('client.example.com');

    expect($capabilities)->toContain('mail.example.com Hello')
        ->and($capabilities)->toContain('SIZE 52428800')
        ->and($capabilities)->toContain('8BITMIME')
        ->and($capabilities)->toContain('HELP');
});

test('SmtpTransport handles connection timeout', function (): void {
    $socket = createTimeoutSocket();

    $transport = new SmtpTransport($socket);
    $transport->connect('slow.example.com', 587);
})->throws(TransportException::class, 'Failed to connect to mail server.');

test('SmtpTransport handles server disconnect', function (): void {
    $socket = createDisconnectingSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '', // Server disconnects, returns empty response
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->mailFrom('sender@example.com');

    // Server disconnects before RCPT TO can complete
    $transport->rcptTo('recipient@example.com');
})->throws(TransportException::class, 'Unexpected SMTP response.');

it('authenticates when the configured auth mode is lowercase "login" (case-insensitive matching)', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '334 VXNlcm5hbWU6',
        '334 UGFzc3dvcmQ6',
        '235 Authentication successful',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->authenticate('user@example.com', 'secret', 'login');

    expect($socket->written)->toContain("AUTH LOGIN\r\n");
});

it(
    'throws when SmtpTransport::authenticate is given an unknown mode instead of skipping authentication',
    function (): void {
        $socket = createMockSocket([
            '220 smtp.example.com ESMTP ready',
        ]);

        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        try {
            $transport->authenticate('user@example.com', 'secret', 'cram-md5');
            $exception = null;
        } catch (TransportException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(TransportException::class)
            ->and($exception->getMessage())->toContain('cram-md5')
            ->and($exception->getSuggestion())->toContain('login')
            ->toContain('plain')
            ->and($socket->written)->toBeEmpty();
    },
);

it('authenticates when the configured auth mode is lowercase "plain"', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '235 Authentication successful',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->authenticate('user@example.com', 'secret', 'plain');

    $expectedCredentials = base64_encode("\0user@example.com\0secret");
    expect($socket->written)->toContain("AUTH PLAIN $expectedCredentials\r\n");
});

it(
    'performs STARTTLS only after confirming a 220 reply, and throws TransportException when the server does not reply 220 to STARTTLS',
    function (): void {
        $socket = createMockSocket([
            '220 smtp.example.com ESMTP ready',
            '500 STARTTLS not supported',
        ]);

        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);
        $transport->startTls();
    },
)->throws(TransportException::class);

it('appends the \r\n.\r\n terminator exactly once and does not dot-stuff the terminator', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("Subject: Test\r\n\r\nHello World");

    $written = $socket->written;
    // The terminator "\r\n.\r\n" appears exactly once at the end of the body write
    $bodyWrite = $written[1]; // second write is the body+terminator
    expect($bodyWrite)->toEndWith("\r\n.\r\n")
        ->and(substr_count($bodyWrite, "\r\n.\r\n"))->toBe(1);
});

it('leaves message lines that do not begin with a dot unchanged', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("Subject: Test\r\n\r\nNormal line\r\nAnother line");

    $written = $socket->written;
    // Lines not starting with dot must be unchanged
    expect($written)->toContain("Subject: Test\r\n\r\nNormal line\r\nAnother line\r\n.\r\n");
});

it(
    'doubles the leading dot on a line consisting solely of "." so it is not treated as the DATA terminator',
    function (): void {
        $socket = createMockSocket([
            '220 smtp.example.com ESMTP ready',
            '354 Start mail input',
            '250 OK',
        ]);

        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);
        $transport->data("Subject: Test\r\n\r\n.");

        $written = $socket->written;
        // A lone "." must be stuffed to ".." so it's not the terminator
        expect($written)->toContain("Subject: Test\r\n\r\n..\r\n.\r\n");
    },
);

it('doubles a leading dot on a message body line that begins with "." in DATA', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("Subject: Test\r\n\r\n.This line starts with a dot");

    $written = $socket->written;
    // The dot-stuffed body should be sent (the leading dot is doubled)
    expect($written)->toContain("Subject: Test\r\n\r\n..This line starts with a dot\r\n.\r\n");
});

test('SmtpTransport handles various SMTP error codes', function (
    int $errorCode,
    string $errorMessage,
): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "$errorCode $errorMessage",
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->mailFrom('sender@example.com');
})->throws(TransportException::class, 'Unexpected SMTP response.')
    ->with([
        '421 - Service not available' => [421, 'Service not available, closing transmission channel'],
        '450 - Mailbox unavailable' => [450, 'Requested mail action not taken: mailbox unavailable'],
        '500 - Syntax error' => [500, 'Syntax error, command unrecognized'],
        '550 - Requested action not taken' => [550, 'Requested action not taken: mailbox unavailable'],
    ]);

function createFailingSocket(): SocketInterface
{
    return new class () implements SocketInterface
    {
        public bool $connected = false;

        public function connect(
            string $host,
            int $port,
            ?string $encryption = null,
            ?Duration $timeout = null,
        ): void {
            throw TransportException::connectionFailed(host: $host, port: $port);
        }

        public function read(): string
        {
            return '';
        }

        public function write(string $data): void {}

        public function enableTls(): bool
        {
            return false;
        }

        public function close(): void {}
    };
}

function createTimeoutSocket(): SocketInterface
{
    return new class () implements SocketInterface
    {
        public bool $connected = false;

        public function connect(
            string $host,
            int $port,
            ?string $encryption = null,
            ?Duration $timeout = null,
        ): void {
            // Simulate timeout by throwing connection failed exception
            throw TransportException::connectionFailed(host: $host, port: $port);
        }

        public function read(): string
        {
            return '';
        }

        public function write(string $data): void {}

        public function enableTls(): bool
        {
            return false;
        }

        public function close(): void {}
    };
}

function createDisconnectingSocket(
    array $responses,
): SocketInterface {
    return new class ($responses) implements SocketInterface
    {
        public private(set) bool $connected = false;

        private int $responseIndex = 0;

        public function __construct(
            private readonly array $responses,
        ) {}

        public function connect(
            string $host,
            int $port,
            ?string $encryption = null,
            ?Duration $timeout = null,
        ): void {
            $this->connected = true;
        }

        public function read(): string
        {
            $response = $this->responses[$this->responseIndex++] ?? '';

            // Simulate disconnect when empty response
            if ($response === '') {
                $this->connected = false;
            }

            return $response;
        }

        public function write(string $data): void {}

        public function enableTls(): bool
        {
            return true;
        }

        public function close(): void
        {
            $this->connected = false;
        }
    };
}

function createMockSocket(
    array $responses,
    bool $tlsSuccess = true,
): MockSocket {
    return Helpers::createMockSocket($responses, $tlsSuccess);
}

it('normalises bare LF and bare CR line endings to CRLF before dot-stuffing', function (
    string $content,
    string $expected,
): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data($content);

    expect($socket->written[1])->toBe($expected);
})->with([
    'bare LF' => ["Subject: Test\n\nline one\nline two", "Subject: Test\r\n\r\nline one\r\nline two\r\n.\r\n"],
    'bare CR' => ["Subject: Test\r\rline", "Subject: Test\r\n\r\nline\r\n.\r\n"],
    'mixed' => ["a\r\nb\nc\rd", "a\r\nb\r\nc\r\nd\r\n.\r\n"],
]);

it('dot-stuffs a line that follows a bare LF so it cannot end DATA early', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("Subject: Test\r\n\r\nbody\n.\r\nMAIL FROM:<evil@example.com>");

    $bodyWrite = $socket->written[1];

    expect($bodyWrite)->toBe("Subject: Test\r\n\r\nbody\r\n..\r\nMAIL FROM:<evil@example.com>\r\n.\r\n")
        ->and(substr_count($bodyWrite, "\r\n.\r\n"))->toBe(1)
        ->and($bodyWrite)->not->toContain("\n.\r\n" . 'MAIL');
});

it('dot-stuffs a line that follows a bare CR', function (): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '354 Start mail input',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $transport->data("body\r.hidden");

    expect($socket->written[1])->toBe("body\r\n..hidden\r\n.\r\n");
});

it('rejects CR, LF or NUL in a MAIL FROM address before writing the command', function (string $address): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    expect(fn () => $transport->mailFrom($address))
        ->toThrow(TransportException::class, 'SMTP command injection attempt detected in MAIL FROM address.')
        ->and($socket->written)->toBe([]);
})->with([
    'CRLF' => ["a@x.com>\r\nRCPT TO:<victim@y.com"],
    'bare LF' => ["a@x.com\nRSET"],
    'bare CR' => ["a@x.com\rRSET"],
    'NUL' => ["a@x.com\x00"],
]);

it('rejects CR, LF or NUL in a RCPT TO address before writing the command', function (string $address): void {
    $socket = createMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
    ]);

    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    expect(fn () => $transport->rcptTo($address))
        ->toThrow(TransportException::class, 'SMTP command injection attempt detected in RCPT TO address.')
        ->and($socket->written)->toBe([]);
})->with([
    'CRLF' => ["a@x.com>\r\nRCPT TO:<victim@y.com"],
    'bare LF' => ["a@x.com\nDATA"],
    'bare CR' => ["a@x.com\rDATA"],
    'NUL' => ["a@x.com\x00"],
]);

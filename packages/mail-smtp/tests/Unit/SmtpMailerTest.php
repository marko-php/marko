<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp\Tests\Unit;

use Marko\Mail\Address;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exceptions\MessageException;
use Marko\Mail\Exceptions\TransportException;
use Marko\Mail\Message;
use Marko\Mail\Smtp\SmtpMailer;
use Marko\Mail\Smtp\SmtpTransport;
use Marko\Mail\Smtp\SocketInterface;
use ReflectionProperty;
use Throwable;
use Time\Duration;

it('throws a loud TransportException when the server rejects a RCPT TO recipient', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '550 No such user here', // RCPT TO rejected
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('unknown@example.com')
        ->subject('Test')
        ->text('Hello');

    expect(fn () => $mailer->send($message))
        ->toThrow(TransportException::class, 'Unexpected SMTP response.');
});

it('sends one RCPT TO command per recipient across to, cc, and bcc', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO (to)
        '250 OK', // RCPT TO (cc)
        '250 OK', // RCPT TO (bcc)
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('to@example.com')
        ->cc('cc@example.com')
        ->bcc('bcc@example.com')
        ->subject('Multi-recipient test')
        ->text('Hello');

    $result = $mailer->send($message);

    $written = implode('', $socket->written);

    expect($result)->toBeTrue()
        ->and($written)->toContain("RCPT TO:<to@example.com>\r\n")
        ->and($written)->toContain("RCPT TO:<cc@example.com>\r\n")
        ->and($written)->toContain("RCPT TO:<bcc@example.com>\r\n")
        ->and(substr_count($written, 'RCPT TO:'))->toBe(3);
});

test('SmtpMailer implements MailerInterface', function (): void {
    $transport = createSmtpMockTransport();
    $mailer = new SmtpMailer($transport);

    expect($mailer)->toBeInstanceOf(MailerInterface::class);
});

test('SmtpMailer sends simple text email', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com', 'Sender')
        ->to('recipient@example.com', 'Recipient')
        ->subject('Test Subject')
        ->text('Hello, this is a test email.');

    $result = $mailer->send($message);

    expect($result)->toBeTrue();

    $written = $socket->written;
    $writtenString = implode('', $written);

    // Verify SMTP commands
    expect($writtenString)->toContain('MAIL FROM:<sender@example.com>')
        ->and($writtenString)->toContain('RCPT TO:<recipient@example.com>')
        ->and($writtenString)->toContain('DATA')
        ->and($writtenString)->toContain('From: Sender <sender@example.com>')
        ->and($writtenString)->toContain('To: Recipient <recipient@example.com>')
        ->and($writtenString)->toContain('Subject: Test Subject')
        ->and($writtenString)->toContain('Content-Type: text/plain')
        ->and($writtenString)->toContain('Hello, this is a test email.');

    // Verify email headers and content
});

test('SmtpMailer sends HTML email', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('HTML Email')
        ->html('<html lang=""><body><h1>Hello</h1></body></html>');

    $result = $mailer->send($message);

    expect($result)->toBeTrue();

    $written = $socket->written;
    $writtenString = implode('', $written);

    // Verify Content-Type is HTML (note: = is encoded as =3D in quoted-printable)
    expect($writtenString)->toContain('Content-Type: text/html')
        ->and($writtenString)->toContain('<html lang=3D""><body><h1>Hello</h1></body></html>');
});

test('SmtpMailer sends multipart email', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Multipart Email')
        ->text('Plain text version')
        ->html('<html lang=""><body>HTML version</body></html>');

    $result = $mailer->send($message);

    expect($result)->toBeTrue();

    $written = $socket->written;
    $writtenString = implode('', $written);

    // Verify multipart structure
    expect($writtenString)->toContain('Content-Type: multipart/alternative')
        ->and($writtenString)->toContain('boundary=')
        ->and($writtenString)->toContain('Content-Type: text/plain')
        ->and($writtenString)->toContain('Content-Type: text/html')
        ->and($writtenString)->toContain('Plain text version')
        ->and($writtenString)->toContain('HTML version');
});

test('SmtpMailer handles attachments', function (): void {
    // Create a temporary file for attachment
    $tempFile = tempnam(sys_get_temp_dir(), 'marko-attachment-');
    file_put_contents($tempFile, 'This is attachment content');

    try {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Email with Attachment')
            ->text('See attached file.')
            ->attach($tempFile, 'document.txt', 'text/plain');

        $result = $mailer->send($message);

        expect($result)->toBeTrue();

        $written = $socket->written;
        $writtenString = implode('', $written);

        // Verify multipart/mixed for attachments
        expect($writtenString)->toContain('Content-Type: multipart/mixed')
            ->and($writtenString)->toContain('Content-Disposition: attachment; filename="document.txt"')
            ->and($writtenString)->toContain('Content-Transfer-Encoding: base64');

        // Verify the attachment content is base64 encoded
        $encodedContent = base64_encode('This is attachment content');
        expect($writtenString)->toContain($encodedContent);
    } finally {
        unlink($tempFile);
    }
});

test('SmtpMailer handles inline images', function (): void {
    // Create a temporary image file
    $tempImage = tempnam(sys_get_temp_dir(), 'marko-inline-');
    // Create a minimal PNG (1x1 transparent pixel)
    $pngData = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    );
    file_put_contents($tempImage, $pngData);

    try {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Email with Inline Image')
            ->html('<html lang=""><body><img src="cid:logo123" alt=""></body></html>')
            ->embed($tempImage, 'logo123', 'logo.png', 'image/png');

        $result = $mailer->send($message);

        expect($result)->toBeTrue();

        $written = $socket->written;
        $writtenString = implode('', $written);

        // Verify multipart/related structure for inline images
        expect($writtenString)->toContain('Content-Type: multipart/related')
            ->and($writtenString)->toContain('Content-ID: <logo123>')
            ->and($writtenString)->toContain('Content-Disposition: inline; filename="logo.png"');
    } finally {
        unlink($tempImage);
    }
});

test('SmtpMailer sets proper headers', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '250 OK', // RCPT TO (Cc)
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com', 'Sender Name')
        ->to('recipient@example.com', 'Recipient Name')
        ->cc('cc@example.com', 'CC Name')
        ->replyTo('reply@example.com', 'Reply Name')
        ->subject('Test Subject')
        ->priority(1)
        ->header('X-Custom-Header', 'custom-value')
        ->text('Hello');

    $result = $mailer->send($message);

    expect($result)->toBeTrue();

    $written = $socket->written;
    $writtenString = implode('', $written);

    // Verify all headers are set correctly
    expect($writtenString)->toContain('From: Sender Name <sender@example.com>')
        ->and($writtenString)->toContain('To: Recipient Name <recipient@example.com>')
        ->and($writtenString)->toContain('Cc: CC Name <cc@example.com>')
        ->and($writtenString)->toContain('Reply-To: Reply Name <reply@example.com>')
        ->and($writtenString)->toContain('Subject: Test Subject')
        ->and($writtenString)->toContain('MIME-Version: 1.0')
        ->and($writtenString)->toContain('X-Priority: 1')
        ->and($writtenString)->toContain('X-Custom-Header: custom-value');
});

test('SmtpMailer throws on no recipients', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->subject('No Recipients')
        ->text('This has no recipients');

    $mailer->send($message);
})->throws(MessageException::class, 'No recipients specified');

it('throws MessageException from a hand-built SmtpMailer when the message has no sender', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $mailer = new SmtpMailer($transport);
    $message = Message::create()
        ->to('rcpt@example.com')
        ->subject('No Sender')
        ->text('This has no sender');

    expect(fn () => $mailer->send($message))->toThrow(MessageException::class, 'No sender specified')
        ->and(implode('', $socket->written))->not->toContain('MAIL FROM');
});

test('SmtpMailer generates correct MIME boundaries', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Test Boundaries')
        ->text('Plain text version')
        ->html('<html lang=""><body>HTML version</body></html>');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // Verify boundary has correct prefix format
    expect($writtenString)->toMatch('/boundary="=_Part_[a-f0-9]{32}"/');

    // Extract boundaries and verify they are unique
    preg_match_all('/boundary="(=_Part_[a-f0-9]{32})"/', $writtenString, $matches);
    $boundaries = $matches[1];

    // For multipart/alternative, there should be exactly one boundary
    expect($boundaries)->toHaveCount(1);

    // Verify boundary is used correctly in content
    $boundary = $boundaries[0];
    expect($writtenString)->toContain("--$boundary")
        ->and($writtenString)->toContain("--$boundary--");
});

test('SmtpMailer handles ASCII subjects without encoding', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    // Plain ASCII subject
    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Hello World')
        ->text('Test body');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // ASCII subjects should NOT be RFC 2047 encoded
    expect($writtenString)->toContain('Subject: Hello World')
        ->and($writtenString)->not->toContain('=?UTF-8?');
});

test('SmtpMailer handles UTF-8 subjects', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    // UTF-8 subject with non-ASCII characters
    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Привет мир')
        ->text('Test body');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // UTF-8 subject should be RFC 2047 encoded (base64 or quoted-printable)
    // Format: =?UTF-8?B?base64encoded?= or =?UTF-8?Q?quotedprintable?=
    expect($writtenString)->toMatch('/Subject: =\?UTF-8\?[BQ]\?.+\?=/');
});

test('SmtpMailer generates correct Content-ID for inline', function (): void {
    // Create a temporary image file
    $tempImage = tempnam(sys_get_temp_dir(), 'marko-inline-');
    $pngData = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    );
    file_put_contents($tempImage, $pngData);

    try {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        // Use a specific content ID
        $contentId = 'unique-image-123';

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Email with Inline')
            ->html('<html lang=""><body><img src="cid:' . $contentId . '" alt=""></body></html>')
            ->embed($tempImage, $contentId, 'image.png', 'image/png');

        $mailer->send($message);

        $writtenString = implode('', $socket->written);

        // Content-ID should be wrapped in angle brackets per RFC 2045
        expect($writtenString)->toContain("Content-ID: <$contentId>")
            ->and($writtenString)->toContain("cid:$contentId")
            ->and($writtenString)->toContain('Content-Disposition: inline');

        // Also verify the HTML references the CID correctly

        // Verify inline disposition
    } finally {
        unlink($tempImage);
    }
});

test('SmtpMailer handles message priority headers', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    // High priority message (1 = highest)
    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Urgent Message')
        ->priority(1)
        ->text('This is urgent!');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // X-Priority header should be set
    expect($writtenString)->toContain('X-Priority: 1');
});

test('SmtpMailer handles different priority levels', function (): void {
    // Test priority 3 (normal)
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Normal Priority')
        ->priority(3)
        ->text('Normal message');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);
    expect($writtenString)->toContain('X-Priority: 3');
});

test('SmtpMailer omits priority header when not set', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('No Priority')
        ->text('Normal message without priority');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // X-Priority should NOT be present
    expect($writtenString)->not->toContain('X-Priority');
});

test('SmtpMailer generates Content-ID with special characters', function (): void {
    // Create a temporary image file
    $tempImage = tempnam(sys_get_temp_dir(), 'marko-inline-');
    $pngData = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
    );
    file_put_contents($tempImage, $pngData);

    try {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        // Content ID with dots and hyphens (common in email)
        $contentId = 'logo.v2-2024';

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Email with Special CID')
            ->html('<html lang=""><body><img src="cid:' . $contentId . '" alt=""></body></html>')
            ->embed($tempImage, $contentId, 'logo.png', 'image/png');

        $mailer->send($message);

        $writtenString = implode('', $socket->written);

        // Content-ID should preserve special characters
        expect($writtenString)->toContain("Content-ID: <$contentId>");
    } finally {
        unlink($tempImage);
    }
});

test('SmtpMailer encodes headers properly', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Test Headers')
        ->header('X-Test-Header', 'simple-value')
        ->header('X-Numeric', '12345')
        ->text('Test body');

    $mailer->send($message);

    $writtenString = implode('', $socket->written);

    // Verify headers are properly formatted
    expect($writtenString)
        ->toContain('X-Test-Header: simple-value')
        ->and($writtenString)->toContain('X-Numeric: 12345')
        ->and($writtenString)->toContain('MIME-Version: 1.0')
        ->and($writtenString)->toContain('Content-Type: text/plain; charset=UTF-8');
});

test('SmtpMailer generates unique boundaries for nested multipart', function (): void {
    // Create a temporary file for attachment
    $tempFile = tempnam(sys_get_temp_dir(), 'marko-attachment-');
    file_put_contents($tempFile, 'Attachment content');

    try {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        // Message with text, HTML, AND attachment requires nested boundaries
        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Nested Boundaries')
            ->text('Plain text')
            ->html('<html lang=""><body>HTML</body></html>')
            ->attach($tempFile, 'file.txt', 'text/plain');

        $mailer->send($message);

        $writtenString = implode('', $socket->written);

        // Extract all boundaries
        preg_match_all('/boundary="(=_Part_[a-f0-9]{32})"/', $writtenString, $matches);
        $boundaries = $matches[1];

        // Should have 2 boundaries: mixed (outer) and alternative (inner)
        expect($boundaries)->toHaveCount(2)
            ->and(array_unique($boundaries))->toHaveCount(2);

        // Verify boundaries are unique (no conflicts)
    } finally {
        unlink($tempFile);
    }
});

test('SmtpMailer sendRaw sends pre-formatted message', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        '250 OK', // RCPT TO
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $rawMessage = "From: sender@example.com\r\n";
    $rawMessage .= "To: recipient@example.com\r\n";
    $rawMessage .= "Subject: Raw Email\r\n";
    $rawMessage .= "MIME-Version: 1.0\r\n";
    $rawMessage .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $rawMessage .= "\r\n";
    $rawMessage .= 'This is a raw email body.';

    $result = $mailer->sendRaw('recipient@example.com', $rawMessage);

    expect($result)->toBeTrue();

    $written = $socket->written;
    $writtenString = implode('', $written);

    // Verify the raw message was sent as-is, with the bare From address as envelope sender
    expect($writtenString)->toContain("MAIL FROM:<sender@example.com>\r\n")
        ->and($writtenString)->toContain('RCPT TO:<recipient@example.com>')
        ->and($writtenString)->toContain('Subject: Raw Email')
        ->and($writtenString)->toContain('This is a raw email body.');
});

/**
 * @return string The DATA payload the mailer wrote, without the terminating dot line
 */
function sentDataPayload(
    Message $message,
): string {
    $recipients = count($message->to) + count($message->cc) + count($message->bcc);

    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK', // MAIL FROM
        ...array_fill(0, $recipients, '250 OK'), // one RCPT TO per recipient
        '354 Start mail input', // DATA
        '250 OK', // End of DATA
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    new SmtpMailer($transport)->send($message);

    $written = $socket->written;
    $payload = (string) end($written);

    return substr($payload, 0, -strlen("\r\n.\r\n"));
}

it(
    'separates the header section from the body with an empty line',
    function (Message $message, string $bodyStart): void {
        [$headerSection, $body] = explode("\r\n\r\n", sentDataPayload($message), 2) + ['', ''];

        expect($headerSection)->toStartWith('From: ')
            ->and($headerSection)->toContain('MIME-Version: 1.0')
            ->and($headerSection)->not->toContain('--=_Part_')
            ->and($body)->toStartWith($bodyStart);
    },
)->with([
    'plain text' => [
        fn (): Message => Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Hi')
            ->text('Hello'),
        'Hello',
    ],
    'multipart alternative' => [
        fn (): Message => Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Hi')
            ->text('Hello')
            ->html('<p>Hello</p>'),
        '--=_Part_',
    ],
]);

it('RFC-2047 encodes non-ASCII display names in address headers', function (): void {
    $payload = sentDataPayload(
        Message::create()
            ->from('sender@example.com', 'Rémy')
            ->to('recipient@example.com', 'Jürg Müller')
            ->cc('copy@example.com', 'Zoë')
            ->replyTo('reply@example.com', 'Ånne')
            ->subject('Hi')
            ->text('Hello'),
    );

    $encoded = fn (string $name): string => '=?UTF-8?B?' . base64_encode($name) . '?=';

    expect($payload)->toContain('From: ' . $encoded('Rémy') . ' <sender@example.com>')
        ->and($payload)->toContain('To: ' . $encoded('Jürg Müller') . ' <recipient@example.com>')
        ->and($payload)->toContain('Cc: ' . $encoded('Zoë') . ' <copy@example.com>')
        ->and($payload)->toContain('Reply-To: ' . $encoded('Ånne') . ' <reply@example.com>');
});

it('keeps ASCII display names readable in address headers', function (): void {
    $payload = sentDataPayload(
        Message::create()
            ->from('sender@example.com', 'Sender')
            ->to('recipient@example.com')
            ->subject('Hi')
            ->text('Hello'),
    );

    expect($payload)->toContain('From: Sender <sender@example.com>');
});

it(
    'takes the envelope sender of a raw message from the angle brackets when the display name is encoded',
    function (): void {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK', // MAIL FROM
            '250 OK', // RCPT TO
            '354 Start mail input', // DATA
            '250 OK', // End of DATA
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $rawMessage = 'From: =?UTF-8?B?' . base64_encode('Rémy') . "?= <sender@example.com>\r\n";
        $rawMessage .= "To: recipient@example.com\r\n";
        $rawMessage .= "Subject: Raw Email\r\n";
        $rawMessage .= "\r\n";
        $rawMessage .= 'Body';

        new SmtpMailer($transport)->sendRaw('recipient@example.com', $rawMessage);

        expect(implode('', $socket->written))->toContain("MAIL FROM:<sender@example.com>\r\n");
    },
);

it(
    'joins headers with CRLF only between distinct headers (no injected CRLF inside a single header)',
    function (): void {
        $socket = new SmtpMockSocket([
            '220 smtp.example.com ESMTP ready',
            '250 OK',
            '250 OK',
            '354 Start mail input',
            '250 OK',
        ]);
        $transport = new SmtpTransport($socket);
        $transport->connect('smtp.example.com', 587);

        $mailer = new SmtpMailer($transport);

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->subject('Clean Subject')
            ->header('X-Trace', 'abc123')
            ->text('body');

        $mailer->send($message);

        $written = implode('', $socket->written);

        // Each header should appear as its own line; X-Trace value must not contain embedded newlines
        $headerBlock = explode("\r\n\r\n", $written)[0];
        $headerLines = explode("\r\n", $headerBlock);
        $traceLines = array_filter($headerLines, fn (string $line) => str_starts_with($line, 'X-Trace:'));

        expect(count($traceLines))->toBe(1)
            ->and(array_first($traceLines))->toBe('X-Trace: abc123');
    },
);

it('still RFC-2047 encodes a Subject containing non-ASCII characters', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('こんにちは')
        ->text('body');

    $mailer->send($message);

    $written = implode('', $socket->written);

    expect($written)->toMatch('/Subject: =\?UTF-8\?[BQ]\?.+\?=/');
});

it('builds a valid header block for a message with legitimate From, To, and Subject', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('alice@example.com', 'Alice')
        ->to('bob@example.com', 'Bob')
        ->subject('Hello Bob')
        ->text('Hi there');

    $result = $mailer->send($message);

    $written = implode('', $socket->written);

    expect($result)->toBeTrue()
        ->and($written)->toContain('From: Alice <alice@example.com>')
        ->and($written)->toContain('To: Bob <bob@example.com>')
        ->and($written)->toContain('Subject: Hello Bob')
        ->and($written)->toContain('MIME-Version: 1.0');
});

it('rejects a custom header value containing CR or LF when building headers', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Test')
        ->text('body');

    // Inject a malicious header value bypassing Message::header() validation
    $reflection = new ReflectionProperty(Message::class, 'headers');
    $reflection->setValue($message, ['X-Evil' => "safe\r\nBcc: injected@evil.com"]);

    expect(fn () => $mailer->send($message))
        ->toThrow(MessageException::class, 'Header injection attempt detected');
});

it('rejects a custom header name containing CR or LF when building headers', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
        '354 Start mail input',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    $message = Message::create()
        ->from('sender@example.com')
        ->to('recipient@example.com')
        ->subject('Test')
        ->text('body');

    // Inject a malicious header name bypassing Message::header() validation
    $reflection = new ReflectionProperty(Message::class, 'headers');
    $reflection->setValue($message, ["X-Evil\r\nBcc" => 'injected@evil.com']);

    expect(fn () => $mailer->send($message))
        ->toThrow(MessageException::class, 'Header injection attempt detected');
});

function createSmtpMockTransport(
    array $responses = [],
): SmtpTransport {
    $socket = new SmtpMockSocket($responses);

    return new SmtpTransport($socket);
}

class SmtpMockSocket implements SocketInterface
{
    public private(set) bool $connected = false;

    private int $responseIndex = 0;

    /** @var array<string> */
    public private(set) array $written = [];

    public function __construct(
        private readonly array $responses = [],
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
        return $this->responses[$this->responseIndex++] ?? '';
    }

    public function write(
        string $data,
    ): void {
        $this->written[] = $data;
    }

    public function enableTls(): bool
    {
        return true;
    }

    public function close(): void
    {
        $this->connected = false;
    }
}

/**
 * @return string The DATA payload for a text message carrying one attachment with the given name
 */
function sentPayloadWithAttachmentNamed(
    string $name,
): string {
    $tempFile = tempnam(sys_get_temp_dir(), 'marko-attachment-');

    try {
        file_put_contents($tempFile, 'data');

        return sentDataPayload(
            Message::create()
                ->from('sender@example.com')
                ->to('recipient@example.com')
                ->text('See attached.')
                ->attach($tempFile, $name, 'text/plain'),
        );
    } finally {
        unlink($tempFile);
    }
}

it('quotes a plain ASCII attachment filename and escapes quotes and backslashes', function (
    string $name,
    string $expected,
): void {
    expect(sentPayloadWithAttachmentNamed($name))
        ->toContain("Content-Disposition: attachment; $expected\r\n");
})->with([
    'plain name' => ['report.txt', 'filename="report.txt"'],
    'double quote' => ['a".txt; size=1', 'filename="a\".txt; size=1"'],
    'backslash' => ['dir\\file.txt', 'filename="dir\\\\file.txt"'],
]);

it('encodes a non-ASCII attachment filename with RFC 2231', function (): void {
    expect(sentPayloadWithAttachmentNamed('archivo español "v2".txt'))->toContain(
        "Content-Disposition: attachment; filename*=UTF-8''archivo%20espa%C3%B1ol%20%22v2%22.txt\r\n",
    );
});

it('encodes an attachment filename containing control characters with RFC 2231', function (): void {
    expect(sentPayloadWithAttachmentNamed("tab\tname.txt"))->toContain(
        "Content-Disposition: attachment; filename*=UTF-8''tab%09name.txt\r\n",
    );
});

it('encodes an inline attachment filename the same way as a regular one', function (): void {
    $tempImage = tempnam(sys_get_temp_dir(), 'marko-inline-');

    try {
        file_put_contents($tempImage, 'png');

        $message = Message::create()
            ->from('sender@example.com')
            ->to('recipient@example.com')
            ->html('<img src="cid:logo" alt="">')
            ->embed($tempImage, 'logo', 'lögo.png', 'image/png');

        expect(sentDataPayload($message))->toContain(
            "Content-Disposition: inline; filename*=UTF-8''l%C3%B6go.png\r\n",
        );
    } finally {
        unlink($tempImage);
    }
});

it('renders a display name holding an address list as a single quoted display name', function (): void {
    $payload = sentDataPayload(
        Message::create()
            ->from('sender@example.com', 'Sender')
            ->to('real@example.com', 'Real')
            ->replyTo('reply@example.com', 'x <attacker@evil.com>, y')
            ->subject('Hi')
            ->text('Hello'),
    );

    expect($payload)->toContain("\r\nReply-To: \"x <attacker@evil.com>, y\" <reply@example.com>\r\n");
});

it('quotes ASCII display names containing specials in every address header', function (): void {
    $payload = sentDataPayload(
        Message::create()
            ->from('sender@example.com', 'Doe, John')
            ->to('recipient@example.com', 'Team "A"')
            ->cc('copy@example.com', 'back\\slash')
            ->subject('Hi')
            ->text('Hello'),
    );

    expect($payload)->toContain('From: "Doe, John" <sender@example.com>')
        ->and($payload)->toContain('To: "Team \"A\"" <recipient@example.com>')
        ->and($payload)->toContain('Cc: "back\\\\slash" <copy@example.com>');
});

it('rejects a sendRaw recipient containing CRLF before writing to the socket', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
        '250 OK',
        '250 OK',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);
    $rawMessage = "From: sender@example.com\r\nSubject: Raw\r\n\r\nBody";

    expect(fn () => $mailer->sendRaw("a@x.com>\r\nRCPT TO:<victim@y.com", $rawMessage))
        ->toThrow(MessageException::class)
        ->and($socket->written)->toBe([]);
});

it('rejects an invalid sendRaw recipient address before writing to the socket', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);

    $mailer = new SmtpMailer($transport);

    expect(fn () => $mailer->sendRaw('not-an-email', "From: a@b.com\r\n\r\nBody"))
        ->toThrow(MessageException::class, "Invalid email address: 'not-an-email'")
        ->and($socket->written)->toBe([]);
});

it('has one MessageException, used for addresses and for missing recipients', function (): void {
    $socket = new SmtpMockSocket([
        '220 smtp.example.com ESMTP ready',
    ]);
    $transport = new SmtpTransport($socket);
    $transport->connect('smtp.example.com', 587);
    $mailer = new SmtpMailer($transport);

    $addressException = null;
    $recipientsException = null;

    try {
        new Address('not-an-address');
    } catch (MessageException $e) {
        $addressException = $e;
    }

    try {
        $mailer->send(Message::create()->from('sender@example.com')->text('No recipients'));
    } catch (Throwable $e) {
        $recipientsException = $e;
    }

    expect($addressException)->toBeInstanceOf(MessageException::class)
        ->and($recipientsException)->toBeInstanceOf(Throwable::class)
        ->and($recipientsException::class)->toBe($addressException::class)
        ->and($addressException::class)->toBe(MessageException::class);
});

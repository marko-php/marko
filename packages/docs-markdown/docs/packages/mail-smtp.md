---
title: marko/mail-smtp
description: SMTP mail driver — delivers emails over SMTP with TLS, authentication, and MIME encoding.
---

SMTP mail driver --- delivers emails over SMTP with TLS, authentication, and MIME encoding. Handles TLS encryption, LOGIN/PLAIN authentication, multipart MIME messages (HTML + text + attachments), and inline images. Configuration comes from `config/mail.php` under the `smtp` key.

Implements `MailerInterface` from [`marko/mail`](/docs/packages/mail/).

## Installation

```bash
composer require marko/mail-smtp
```

This automatically installs `marko/mail`.

## Configuration

Set the SMTP options in your config:

```php title="config/mail.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'from' => [
        'address' => Env::string('MAIL_FROM_ADDRESS', ''),
        'name' => Env::string('MAIL_FROM_NAME', 'My App'),
    ],
    'smtp' => [
        'host' => Env::string('MAIL_HOST', 'localhost'),
        'port' => Env::int('MAIL_PORT', 587, Range::between(1, 65535)),
        'encryption' => Env::string('MAIL_ENCRYPTION', 'tls'),
        'username' => Env::nullableString('MAIL_USERNAME'),
        'password' => Env::nullableString('MAIL_PASSWORD'),
        'auth_mode' => 'login', // 'login' or 'plain'
        'timeout' => 30,
    ],
];
```

| Option | Default | Description |
|---|---|---|
| `host` | `localhost` | SMTP server hostname |
| `port` | `587` | SMTP server port |
| `encryption` | `tls` | Encryption method --- exactly `tls` (STARTTLS), `ssl` (implicit TLS), or `none` for plaintext. Any letter case is accepted (`TLS`, `Tls`, `tls`); any other value, including `null`, throws a `MailException` |
| `username` | `null` | SMTP authentication username |
| `password` | `null` | SMTP authentication password |
| `auth_mode` | `login` | Authentication mode --- `login` or `plain` (any case). An unknown mode throws a `MailException` |
| `timeout` | `30` | Timeout in whole seconds for connecting and for each read; a negative value throws `Marko\Core\Exceptions\InvalidDurationException`. A stalled server, an over-long reply line or an endless multi-line reply throws a `TransportException` and closes the socket |

### Choosing `tls` or `ssl`

The two encryption modes match the two ways mail servers offer TLS, so pick the one your provider documents for the port you use:

- **`tls`** (STARTTLS, usually port `587`) opens a plain TCP connection, sends `EHLO`, upgrades the connection with `STARTTLS`, then sends `EHLO` again before authenticating. Nothing is sent in plain text after the upgrade. The `EHLO` greeting names this machine's host name, or `[127.0.0.1]` when the machine has none.
- **`ssl`** (implicit TLS, usually port `465`) negotiates TLS as soon as the connection opens, before the server's greeting. No `STARTTLS` is sent.

Using `ssl` against a STARTTLS port, or `tls` against an implicit-TLS port, fails with a [`TransportException`](#connection-and-tls-errors) whose reason names the handshake error.

### Upgrade note

`encryption` must now be `ssl`, `tls` or `none` (in any letter case). Other values (`starttls`, `smtps`, an empty string, `null`, `true`) used to connect in plaintext and still authenticate; they now throw a `MailException` when the mailer is resolved. Use `none` for plaintext. An unknown `auth_mode` also throws instead of skipping authentication.

## Usage

### Automatic via Binding

Installing the package binds `MailerInterface` to `SmtpMailer` for you. The container builds the mailer and its `SmtpTransport`, and the module gives `SmtpMailer` a transport that `SmtpMailerFactory::connect()` has connected and authenticated. The connection opens when the mailer is resolved, not at boot.

Inject `MailerInterface` and send emails:

```php title="app/shop/src/Mail/OrderNotifier.php"
<?php

declare(strict_types=1);

namespace App\Shop\Mail;

use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;

class OrderNotifier
{
    public function __construct(
        private MailerInterface $mailer,
    ) {}

    public function notifyShipment(
        string $email,
        string $trackingNumber,
    ): void {
        $message = Message::create()
            ->to($email)
            ->from('orders@example.com', 'Store')
            ->subject('Your order has shipped')
            ->html("<p>Tracking: $trackingNumber</p>");

        $this->mailer->send($message);
    }
}
```

### Message Format

`send()` builds an RFC 5322 message: the header section ends with an empty line before the body, so multipart messages are parsed as MIME parts rather than shown as raw source. Header values are 7-bit ASCII. A non-ASCII subject or display name in `From`, `To`, `Cc` or `Reply-To` is RFC 2047 encoded (`=?UTF-8?B?...?=`). An ASCII name is sent as is when it is plain words, and as an RFC 5322 quoted-string (with `\` and `"` escaped) when it contains specials such as `,`, `<`, `>`, `;`, `@` or `"`. A user-supplied name like `x <attacker@evil.com>, y` therefore stays one display name rather than adding recipients:

```text
From: =?UTF-8?B?UsOpbXk=?= <remy@example.com>
To: Store <orders@example.com>
Reply-To: "x <attacker@evil.com>, y" <contact@example.com>
```

A CR, LF or NUL byte in an address or display name throws `MessageException` (header injection) before anything is encoded.

## Customization

Extend `SmtpMailer` via Preference to customize message building:

```php title="app/web/src/Mail/CustomSmtpMailer.php"
<?php

declare(strict_types=1);

namespace App\Web\Mail;

use Marko\Core\Attributes\Preference;
use Marko\Mail\Smtp\SmtpMailer;

#[Preference(replaces: SmtpMailer::class)]
readonly class CustomSmtpMailer extends SmtpMailer
{
    // Custom SMTP behavior
}
```

A Preference on `SmtpTransport` works too. `SmtpMailer` is a `readonly class`, but `SmtpTransport` is not, so a class that extends the transport must not be `readonly`.

If your replacement mailer has its own constructor, keep a parameter named `$transport`. The module passes the connected transport under that name, and boot fails with an `ArgumentException` without it.

## API Reference

### SmtpMailer

Implements `MailerInterface`. See [`marko/mail`](/docs/packages/mail/) for the full interface contract.

| Method | Description |
|---|---|
| `send(Message $message): bool` | Build and send a `Message` over SMTP --- handles headers, MIME encoding, and attachments |
| `sendRaw(string $to, string $raw): bool` | Send a pre-built raw message string to the given recipient; the envelope sender is the address in the message's `From:` header (inside `<...>` when it has a display name). `$to` is validated as an `Address` first, so an invalid address throws `MessageException` before anything is sent |

### SmtpTransport

Low-level SMTP protocol transport --- manages the socket connection, TLS negotiation, authentication, and envelope commands.

| Method | Description |
|---|---|
| `connect(string $host, int $port, ?string $encryption = null, ?Duration $timeout = null): void` | Open a socket connection to the SMTP server; `$timeout` (a `Time\Duration`, `null` means 30 seconds) applies to the connection and to every read |
| `ehlo(string $hostname): array` | Send the EHLO greeting and return server capabilities |
| `startTls(): void` | Upgrade the connection to TLS encryption |
| `authenticate(string $username, string $password, string $mode = 'LOGIN'): void` | Authenticate with the server using LOGIN or PLAIN |
| `mailFrom(string $address): void` | Set the envelope sender address |
| `rcptTo(string $address): void` | Add an envelope recipient address |
| `data(string $content): void` | Send the message content |
| `quit(): void` | Close the SMTP session and disconnect |

`mailFrom()` and `rcptTo()` throw `TransportException::commandInjection()` when the address contains a CR, LF or NUL byte, before the command is written, so a crafted address cannot inject further SMTP commands or recipients.

### Connection and TLS Errors

Connection and STARTTLS failures throw `TransportException` (from [`marko/mail`](/docs/packages/mail/)). The context includes the operating system's or OpenSSL's reason, so you can tell the causes apart. No raw PHP warning is emitted.

```text
Failed to connect to mail server.
Could not establish connection to smtp.example.com:587 (Connection refused)
```

Typical reasons are `Connection refused` (nothing listening on that port), `Connection timed out` (a firewall dropping packets), `getaddrinfo ... failed` (the host name doesn't resolve) and, with `ssl://`, `certificate verify failed`. A failed STARTTLS handshake throws `TransportException::tlsFailed()`, and its context includes the OpenSSL error, for example `SSL routines::wrong version number` when the port doesn't speak TLS.

`TransportException::connectionFailed($host, $port, ?string $reason = null)` and `tlsFailed($host, ?string $reason = null)` take the reason as an optional last argument, so custom transports can pass one too.

### SmtpConfig

Reads SMTP settings from the `smtp` key in `config/mail.php` via `MailConfig`. The required keys throw `MailException` if absent; `username` and `password` return `null` when not set (no-auth SMTP).

| Method | Required | Description |
|---|---|---|
| `host(): string` | Yes | SMTP server hostname --- throws if missing |
| `port(): int` | Yes | SMTP server port --- throws if missing |
| `encryption(): string` | Yes | Encryption method (`'tls'`, `'ssl'`, or `'none'`) --- throws if missing or any other value |
| `timeout(): Duration` | Yes | Connection and read timeout as a `Time\Duration`, built from the `timeout` config value in seconds --- throws if missing |
| `authMode(): string` | Yes | Authentication mode (`'login'` or `'plain'`) --- throws if missing |
| `username(): ?string` | No | Authentication username; `null` for no-auth SMTP |
| `password(): ?string` | No | Authentication password; `null` for no-auth SMTP |

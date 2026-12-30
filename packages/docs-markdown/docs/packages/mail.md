---
title: marko/mail
description: Mail contracts and message building — compose emails with a fluent API and send them through any mail driver.
---

Mail contracts and message building --- compose emails with a fluent API and send them through any mail driver. This package provides the `MailerInterface`, the fluent `Message` builder, and the `Address` and `Attachment` value objects. It contains no transport implementation; install a driver like `marko/mail-smtp` or `marko/mail-log` for actual delivery. Includes a `mail:test` CLI command for verifying configuration.

**This package does not deliver mail.** Install a driver for that:

- `marko/mail-smtp` --- SMTP transport
- `marko/mail-log` --- Log-based transport (development/testing)

## Installation

```bash
composer require marko/mail
```

Note: You also need an implementation package such as `marko/mail-smtp` or `marko/mail-log`. To build messages from templates with [`view()`](#template-based-emails), also install `marko/view` and a view engine (`marko/view-twig` or `marko/view-latte`).

## Usage

### Building and Sending Messages

Inject the mailer and build messages with the fluent API:

```php title="app/account/src/Mail/WelcomeMailer.php"
<?php

declare(strict_types=1);

namespace App\Account\Mail;

use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;

class WelcomeMailer
{
    public function __construct(
        private MailerInterface $mailer,
    ) {}

    public function sendWelcome(
        string $email,
        string $name,
    ): void {
        $message = Message::create()
            ->to($email, $name)
            ->from('hello@example.com', 'My App')
            ->subject('Welcome!')
            ->html('<h1>Welcome, ' . $name . '!</h1>')
            ->text('Welcome, ' . $name . '!');

        $this->mailer->send($message);
    }
}
```

### Default Sender

`from()` is optional once `mail.from` is configured. Set `MAIL_FROM_ADDRESS` and `MAIL_FROM_NAME` (or `from.address` and `from.name` in `config/mail.php`), and a message with no `from()` is sent from that address:

```php
use Marko\Mail\Message;

$message = Message::create()
    ->to('user@example.com')
    ->subject('Welcome!')
    ->text('Welcome aboard.');
```

An explicit `from()` always wins over the configured sender. A message with neither a `from()` nor a configured address throws `MessageException` when it is sent.

The package default for `from.address` is empty. An empty `MAIL_FROM_NAME=` gives the default name, "Marko Application". To send without a name, set `from.name` to `''` in `config/mail.php`.

The default sender is applied by a `before` plugin on `MailerInterface::send()`, `DefaultSenderPlugin`, which runs after your own plugins. A plugin that sets a sender therefore wins over `mail.from`. See [Plugin Order](#plugin-order).

The default sender is applied on mailers the container builds. A mailer made with `new`, or registered with `$container->instance()`, does not get it.

### Attachments

Attach files from disk or embed inline images:

```php
use Marko\Mail\Message;

$message = Message::create()
    ->to('user@example.com')
    ->from('noreply@example.com')
    ->subject('Your Invoice')
    ->html('<p>Please find your invoice attached.</p>')
    ->attach('/path/to/invoice.pdf')
    ->embed('/path/to/logo.png', 'logo-id');
```

### Template-Based Emails

Build a message with `view()` and `with()`, and the template is rendered for you when you send it, with any mail driver. This needs `marko/view` and a view engine (`marko/view-twig` or `marko/view-latte`) installed. The rendered template replaces the message's `html()` body and leaves `text()` alone.

```php
use Marko\Mail\Message;

$message = Message::create()
    ->to('user@example.com')
    ->from('noreply@example.com')
    ->subject('Order Confirmation')
    ->view('shop::emails/order-confirmation')
    ->with(['order' => $order]);
```

Without `marko/view`, sending throws `ViewNotInstalledException`. Without a view engine, it throws `Marko\View\Exceptions\NoDriverException`.

Templates are rendered on mailers the container builds. A mailer made with `new`, or registered with `$container->instance()`, does not render them.

### Plugin Order

`marko/mail` has two `before` plugins on `MailerInterface::send()`. The order comes from a list in the package's `module.php`:

```php
'before' => [
    OtherPlugins::class,
    DefaultSenderPlugin::class,
],
```

`OtherPlugins::class` is the marker: the plugins a list does not name run there.

- `DefaultSenderPlugin` runs last, so a plugin that sets a sender wins over `mail.from`.
- `MessageTemplatePlugin`, which renders the template, is not named, so it runs at the marker. Plugins at the marker run `vendor` first, then `modules`, then `app`.

An app plugin therefore needs no list to set a sender. It does need one to set the view or its data, because at the marker it runs after the template is rendered. List it before `MessageTemplatePlugin`:

```php title="app/mail/src/Plugin/BrandingPlugin.php"
<?php

declare(strict_types=1);

namespace App\Mail\Plugin;

use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;

#[Plugin(target: MailerInterface::class)]
class BrandingPlugin
{
    #[Before(method: 'send')]
    public function addBranding(
        Message $message,
    ): null {
        $message->with('brand', 'Acme');

        return null;
    }
}
```

```php title="app/mail/module.php"
<?php

declare(strict_types=1);

use App\Mail\Plugin\BrandingPlugin;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Plugin\DefaultSenderPlugin;
use Marko\Mail\Plugin\MessageTemplatePlugin;

return [
    'plugins' => [
        MailerInterface::class => [
            'send' => [
                'before' => [
                    BrandingPlugin::class,
                    MessageTemplatePlugin::class,
                    OtherPlugins::class,
                    DefaultSenderPlugin::class,
                ],
            ],
        ],
    ],
];
```

An app list for `send` replaces the package's list completely; the two are not combined. Keep `DefaultSenderPlugin` after the marker. If you leave it out, it runs at the marker, before the app plugins there, so `mail.from` is applied before such a plugin sets the sender. A plugin that only sets a missing sender then never does, and with no `mail.from` configured the send throws `MessageException`.

Run `marko plugin:list MailerInterface::send` to see the resulting order. See [Plugins](/docs/concepts/plugins/) for the full rules.

### Configuration

The driver package you install is the one that sends. There is no setting to choose it, and installing two fails at boot with a `BindingConflictException` unless your app binds the interface itself.

The `MailConfig` class provides typed access to mail configuration values:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Mail\Config\MailConfig;

class MyService
{
    public function __construct(
        private MailConfig $mailConfig,
    ) {}

    public function setup(): void
    {
        $fromAddress = $this->mailConfig->fromAddress();
        $fromName = $this->mailConfig->fromName();
        $driverConfig = $this->mailConfig->driverConfig('smtp');
    }
}
```

## CLI Commands

| Command | Description |
|---------|-------------|
| `marko mail:test <email>` | Send a test email to verify mail configuration |
| `marko mail:test <email> --subject="Custom Subject"` | Send a test email with a custom subject |

`mail:test` needs a configured sender (`mail.from`), because the test message has no `from()` of its own.

## API Reference

### MailerInterface

```php
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;

public function send(Message $message): bool;
public function sendRaw(
    string $to,
    string $raw,
): bool;
```

Both methods throw `TransportException` on delivery failure. `send()` also throws `MessageException` when the message has no sender and `mail.from` is not configured.

### Message

```php
use Marko\Mail\Message;

public static function create(): self;
public function to(
    string $email,
    ?string $name = null,
): self;
public function cc(
    string $email,
    ?string $name = null,
): self;
public function bcc(
    string $email,
    ?string $name = null,
): self;
public function from(
    string $email,
    ?string $name = null,
): self;
public function replyTo(
    string $email,
    ?string $name = null,
): self;
public function subject(string $subject): self;
public function html(string $html): self;
public function text(string $text): self;
public function attach(
    string $path,
    ?string $name = null,
    ?string $mimeType = null,
): self;
public function embed(
    string $path,
    string $contentId,
    ?string $name = null,
    ?string $mimeType = null,
): self;
public function header(
    string $name,
    string $value,
): self;  // throws MessageException if name or value contains CR/LF
public function priority(int $priority): self;
public function view(string $template): self;
public function with(
    array|string $key,
    mixed $value = null,
): self;
```

### Address

```php
<?php

declare(strict_types=1);

namespace Marko\Mail;

readonly class Address
{
    public string $email;
    public ?string $name;

    public function toString(): string;
    public function formatDisplayName(): string;
}
```

The `Address` constructor throws `MessageException` if the email address is invalid or if the display name contains CR or LF characters (mail header injection protection).

`toString()` renders `Name <email>`. `formatDisplayName()` returns the name unchanged when it is plain RFC 5322 words, and wraps it in a quoted-string (escaping `\` and `"`) when it contains specials such as `,`, `<`, `>`, `;`, `@`, `.` or `"`, so `new Address('real@example.com', 'x <attacker@evil.com>, y')` renders as `"x <attacker@evil.com>, y" <real@example.com>`, a single address.

### Attachment

```php
use Marko\Mail\Attachment;

public static function fromPath(
    string $path,
    ?string $name = null,
    ?string $mimeType = null,
): self;
public static function fromContent(
    string $content,
    string $name,
    string $mimeType = 'application/octet-stream',
): self;
public static function inline(
    string $path,
    string $contentId,
    ?string $name = null,
    ?string $mimeType = null,
): self;
```

Every `Attachment` is validated on creation, so a filename or type taken from user input cannot inject MIME headers. It throws `MessageException` when:

- the name, mime type or content ID contains a CR, LF or NUL character
- the mime type is not a bare `type/subtype` pair of RFC 2045 tokens (parameters such as `; charset=UTF-8` are rejected)
- the content ID uses characters outside the RFC 5322 msg-id set (letters, digits, `.`, `@` and ``!#$%&'*+-/=?^_`{|}~``; no angle brackets or spaces)

The `marko/mail-smtp` driver renders non-ASCII filenames with RFC 2231 encoding (`filename*=UTF-8''...`).

### MailConfig

```php
use Marko\Mail\Config\MailConfig;

public function ensureConfigExists(): void;
public function fromAddress(): string;
public function fromName(): string;
public function driverConfig(string $driver): array;
```

### Exceptions

All exceptions live in `Marko\Mail\Exceptions` and extend `MailException`.

| Exception | Description |
|-----------|-------------|
| `MailException` | Base exception for all mail errors --- includes `getContext()` and `getSuggestion()` methods |
| `MessageException` | Thrown for invalid email addresses, missing or invalid attachments, no recipients, or no sender |
| `NoDriverException` | Thrown when a mail interface is resolved and no driver package is installed |
| `TransportException` | Thrown on delivery failures --- connection errors, TLS failures, authentication failures, unexpected SMTP responses |
| `ViewNotInstalledException` | Thrown when sending a message built with `view()` while `marko/view` is not installed |

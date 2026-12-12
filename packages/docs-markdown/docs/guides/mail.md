---
title: Mail
description: Send emails with pluggable transports — SMTP, log, or custom.
---

Marko's mail system provides a clean interface for sending emails with pluggable transports. Code against `MailerInterface` and swap between SMTP, log, or custom transports by changing the installed driver package.

## Setup

```bash
composer require marko/mail marko/mail-smtp
```

Set your SMTP server and the default "from" address in `config/mail.php`. Keys you leave out keep the package defaults:

```php title="config/mail.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'from' => [
        'address' => Env::string('MAIL_FROM_ADDRESS', ''),
        'name' => Env::string('MAIL_FROM_NAME', 'My App'),
    ],
    'smtp' => [
        'host' => Env::string('MAIL_HOST', 'localhost'),
        'port' => Env::int('MAIL_PORT', 587),
        'username' => Env::nullableString('MAIL_USERNAME'),
        'password' => Env::nullableString('MAIL_PASSWORD'),
    ],
];
```

## Sending Mail

```php title="app/blog/src/Service/NotificationService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;

readonly class NotificationService
{
    public function __construct(
        private MailerInterface $mailer,
    ) {}

    public function notifyAuthor(
        string $email,
        string $postTitle,
    ): void {
        $message = Message::create()
            ->to($email)
            ->subject("Your post '{$postTitle}' was published")
            ->text('Congratulations! Your post is now live.');

        $this->mailer->send($message);
    }
}
```

## Available Transports

| Package | Transport | Best For |
|---|---|---|
| `marko/mail-smtp` | SMTP server | Production |
| `marko/mail-log` | Log file | Development, testing |

## Switching Transports

Each driver package binds `MailerInterface` in its own `module.php`, so switching transports is a Composer swap:

```bash
composer remove marko/mail-smtp
composer require marko/mail-log
```

`marko/mail-log` refuses to boot in production unless `mail-log.allow_production` is `true`.

## Next Steps

- [Queues](/docs/guides/queues/) — send mail in the background
- [Events](/docs/concepts/events/) — trigger mail from events
- [Mail package reference](/docs/packages/mail/) — full API details

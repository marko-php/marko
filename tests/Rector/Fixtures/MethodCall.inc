<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\MethodCall;

class Mailer
{
    public function send(
        string $to,
        string $subject,
    ): void {}

    public function welcome(
        string $to,
    ): void {
        $this->send(to: $to, subject: 'Welcome');
    }
}

$mailer = new Mailer();
$mailer->send(to: 'jane@example.com', subject: 'Hi');

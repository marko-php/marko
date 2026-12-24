<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\NullsafeMethodCall;

class Mailer
{
    public function send(
        string $to,
        string $subject,
    ): void {}
}

function notify(
    ?Mailer $mailer,
): void {
    $mailer?->send(to: 'jane@example.com', subject: 'Hi');
}

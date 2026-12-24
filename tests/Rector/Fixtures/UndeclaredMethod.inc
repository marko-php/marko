<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\UndeclaredMethod;

/**
 * @method string send(string $to, string $subject)
 * @method static string queue(string $to, string $subject)
 */
class Proxy
{
    public function __call(
        string $name,
        array $arguments,
    ): string {
        return $name . implode(',', array_keys($arguments));
    }

    public static function __callStatic(
        string $name,
        array $arguments,
    ): string {
        return $name . implode(',', array_keys($arguments));
    }

    private function hidden(
        string $to,
    ): string {
        return $to;
    }
}

class Outbox
{
    public function deliver(
        string $to,
        string $subject,
    ): string {
        return $to . $subject;
    }
}

/**
 * @mixin Outbox
 */
class Forwarder
{
    public function __call(
        string $name,
        array $arguments,
    ): string {
        return $name . implode(',', array_keys($arguments));
    }
}

function notify(
    Proxy $proxy,
    ?Proxy $maybeProxy,
    Forwarder $forwarder,
    Outbox $outbox,
    $unknown,
    string $deliver,
): void {
    $proxy->send(to: 'a', subject: 'b');
    $maybeProxy?->send(to: 'a', subject: 'b');
    Proxy::queue(to: 'a', subject: 'b');
    $proxy->hidden(to: 'a');
    $forwarder->deliver(to: 'a', subject: 'b');
    $unknown->deliver(to: 'a', subject: 'b');
    $outbox->$deliver(to: 'a', subject: 'b');
}

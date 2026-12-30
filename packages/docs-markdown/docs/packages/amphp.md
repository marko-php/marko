---
title: marko/amphp
description: Async event loop foundation for Marko — runs the Revolt event loop and provides the pubsub:listen command for long-lived subscriber processes.
---

Async event loop foundation for Marko — runs the [Revolt event loop](https://revolt.run) and provides the `pubsub:listen` command for long-lived subscriber processes. This package provides `EventLoopRunner`, which wraps `EventLoop::run()` with lifecycle control, and `PubSubListenCommand`, which subscribes to the configured channels via [`marko/pubsub`](/docs/packages/pubsub/) and dispatches each message through `MessageHandlerInterface`. [marko/broadcasting-amphp](/docs/packages/broadcasting-amphp/) depends on this package. The pub/sub drivers ([marko/pubsub-redis](/docs/packages/pubsub-redis/), [marko/pubsub-pgsql](/docs/packages/pubsub-pgsql/)) don't: install it next to one of them to use `pubsub:listen`. You only need to interact with the event loop directly if you are writing an async driver or need to manage the event loop lifecycle yourself.

## Installation

```bash
composer require marko/amphp
```

`marko/amphp` requires `marko/pubsub`. For `pubsub:listen`, also install a pub/sub driver such as [marko/pubsub-redis](/docs/packages/pubsub-redis/).

## Configuration

```php title="config/amphp.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'shutdown_timeout' => Env::int('AMPHP_SHUTDOWN_TIMEOUT', 30, Range::atLeast(0)),
    'channels' => Env::list('AMPHP_CHANNELS', []),
];
```

| Key                | Env var                    | Default | Description |
|--------------------|----------------------------|---------|-------------|
| `shutdown_timeout` | `AMPHP_SHUTDOWN_TIMEOUT`   | `30`    | Seconds the listener may take to finish the message it is handling after `SIGINT` or `SIGTERM`. `0` stops at once |
| `channels`         | `AMPHP_CHANNELS`           | `[]`    | Comma-separated list of pub/sub channels the `pubsub:listen` command subscribes to |

The `channels` key is required for `pubsub:listen` to function. If it is empty, the command throws `AmphpException::noChannelsConfigured()` on startup.

## Usage

### Starting the subscriber process

The package ships no message handler. Implement `MessageHandlerInterface` and bind it, or `pubsub:listen` fails with a `BindingException`:

```php title="app/mymodule/src/OrderMessageHandler.php"
<?php

declare(strict_types=1);

namespace App\Mymodule;

use Marko\Amphp\Command\MessageHandlerInterface;
use Marko\PubSub\Message;

class OrderMessageHandler implements MessageHandlerInterface
{
    public function handle(Message $message): void
    {
        $data = json_decode($message->payload, true);
        // $message->channel tells you which channel delivered the message
    }
}
```

```php title="app/mymodule/module.php"
<?php

declare(strict_types=1);

use App\Mymodule\OrderMessageHandler;
use Marko\Amphp\Command\MessageHandlerInterface;

return [
    'bindings' => [
        MessageHandlerInterface::class => OrderMessageHandler::class,
    ],
];
```

Configure which channels to subscribe to via the `AMPHP_CHANNELS` environment variable (comma-separated), then run `pubsub:listen`:

```bash
AMPHP_CHANNELS=orders,notifications marko pubsub:listen
```

Or set `channels` in `config/amphp.php`:

```php title="config/amphp.php"
<?php

declare(strict_types=1);

return [
    'shutdown_timeout' => 30,
    'channels'         => ['orders', 'notifications'],
];
```

Then start the listener:

```bash
marko pubsub:listen
```

The command subscribes to all configured channels via `SubscriberInterface`, dispatches each incoming message through `MessageHandlerInterface`, and shuts down on `SIGINT` or `SIGTERM`. Press `Ctrl+C` to stop the listener gracefully. A second signal while it is stopping is ignored.

The listener exits with code `0` after a signal. If the subscription ends without one, it exits with code `1`, so a supervisor restarts it.

After a signal, the listener has `shutdown_timeout` seconds to finish the message it is handling. If your process manager force-kills sooner than that, raise its stop timeout to at least `shutdown_timeout`. The limit applies to handlers that yield to the event loop. A blocking handler cannot be interrupted.

### Development server auto-detection

When using [marko/devserver](/docs/packages/devserver/), `marko up` starts the listener on its own once it is configured: a pub/sub driver, a bound `MessageHandlerInterface` and at least one channel.

Do not add `pubsub:listen` to `dev.processes` as well, because two listeners would handle each message twice. Coming from 0.16? See [Development Tools](/docs/guides/upgrading/0-17/#development-tools) in the upgrade guide.

### When you need this package directly

Most applications do not interact with `EventLoopRunner` or `AmphpConfig` directly. You need this package when:

- Writing a custom async driver that schedules work on the Revolt event loop
- Testing code that needs to control event loop start/stop
- Configuring the shutdown timeout via `AMPHP_SHUTDOWN_TIMEOUT` environment variable

```php title="app/mymodule/src/MyAsyncDriver.php"
<?php

declare(strict_types=1);

namespace App\Mymodule;

use Marko\Amphp\EventLoopRunner;
use Revolt\EventLoop;

class MyAsyncDriver
{
    public function __construct(
        private EventLoopRunner $eventLoopRunner,
    ) {}

    public function start(): void
    {
        // Schedule async work on the event loop before running
        EventLoop::defer(function (): void {
            // ... async work ...
        });

        $this->eventLoopRunner->run(); // blocks until the loop exits
    }

    public function stop(): void
    {
        $this->eventLoopRunner->stop();
    }
}
```

## API Reference

### EventLoopRunner

```php
public function run(): void;
public function stop(): void;
public function isRunning(): bool;
```

### AmphpConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `amphp.*` keys, marked `#[ConfigSection('amphp')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `int $shutdownTimeout` | `amphp.shutdown_timeout`, in seconds |
| `array $channels` | `amphp.channels`, a list of channel name strings |

A missing key or a value of the wrong type stops the boot.

### PubSubListenCommand

Registered as `pubsub:listen`. No public API beyond the `CommandInterface` contract.

### AmphpException

Extends `MarkoException` — the base exception for all errors thrown by this package.

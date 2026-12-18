# marko/amphp

Async event loop foundation for Marko -- runs the Revolt event loop and provides the `pubsub:listen` command for long-lived subscriber processes.

## Overview

`marko/amphp` integrates the [amphp/amp](https://amphp.org/) async runtime into the Marko framework. It wraps the Revolt event loop in an `EventLoopRunner` that can be started and stopped cleanly, and registers the `pubsub:listen` console command for running long-lived subscriber processes.

`marko/broadcasting-amphp` installs this package automatically. The pub/sub drivers do not: install it next to one of them to use `pubsub:listen`.

## Installation

```bash
composer require marko/amphp
```

## Usage

### Running the event loop

```php
use Marko\Amphp\EventLoopRunner;
use Revolt\EventLoop;

// Schedule async work, then run the loop
EventLoop::defer(function (): void {
    // ... async work ...
});

$runner = new EventLoopRunner();
$runner->run(); // blocks until the loop exits
```

### Starting the pub/sub listener

Install a pub/sub driver, bind your own `MessageHandlerInterface` implementation, and list the channels in `AMPHP_CHANNELS`. Then start a long-lived subscriber process:

```bash
AMPHP_CHANNELS=orders marko pubsub:listen
```

The command passes each message to your handler and blocks until stopped with `Ctrl+C`.

### Stopping the loop programmatically

```php
$runner->stop();       // stops the loop if running
$runner->isRunning();  // returns bool
```

## API Reference

### `EventLoopRunner`

Wraps `Revolt\EventLoop` for lifecycle management.

| Method | Return | Description |
|--------|--------|-------------|
| `run()` | `void` | Starts the event loop; blocks until the loop exits. |
| `stop()` | `void` | Stops the event loop if it is currently running. |
| `isRunning()` | `bool` | Returns whether the event loop is active. |

### `AmphpConfig`

A typed config object for the `amphp.*` keys, with public readonly properties.

| Property | Type | Description |
|----------|------|-------------|
| `$shutdownTimeout` | `int` | `amphp.shutdown_timeout` (seconds). |
| `$channels` | `array` | `amphp.channels`, the channel names. |

### `PubSubListenCommand`

Console command (`pubsub:listen`) that starts the event loop runner and keeps the process alive for pub/sub subscribers.

## Documentation

Full usage, API reference, and examples: [marko/amphp](https://marko.build/docs/packages/amphp/)

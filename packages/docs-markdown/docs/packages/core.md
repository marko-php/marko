---
title: marko/core
description: The foundation of Marko — provides dependency injection, modules, plugins, events, and preferences so you can extend any class without modifying its source.
---

The foundation of Marko — provides dependency injection, modules, plugins, events, and preferences so you can extend any class without modifying its source. Core gives you the extensibility primitives: replace any class with `#[Preference]`, modify any method with `#[Before]`/`#[After]` plugins, react to events with `#[Observer]`. Everything is a module, and modules are discovered automatically from `vendor/`, `modules/`, and `app/`.

## Installation

```bash
composer require marko/core
```

Note: Most applications install this via a metapackage or implementation package.

## Usage

### Replacing Classes with Preferences

Override any class globally without touching its source:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Core\Attributes\Preference;
use Vendor\Package\OriginalService;

#[Preference(replaces: OriginalService::class)]
class MyService extends OriginalService
{
    public function doSomething(): string
    {
        // Your implementation
        return 'custom behavior';
    }
}
```

Anywhere `OriginalService` is injected, `MyService` is provided instead.

### Modifying Methods with Plugins

Intercept method calls without replacing the whole class:

```php title="app/billing/src/Plugin/PaymentValidationPlugin.php"
<?php

declare(strict_types=1);

namespace App\Billing\Plugin;

use App\Billing\Service\PaymentService;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: PaymentService::class)]
class PaymentValidationPlugin
{
    #[Before]
    public function charge(
        float $amount,
    ): null|array {
        // Modify input — return an array to replace the arguments
        return [$amount * 1.1]; // Add 10% fee
    }
}
```

```php title="app/billing/src/Plugin/PaymentAuditPlugin.php"
<?php

declare(strict_types=1);

namespace App\Billing\Plugin;

use App\Billing\Receipt;
use App\Billing\Service\PaymentService;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: PaymentService::class)]
class PaymentAuditPlugin
{
    #[After]
    public function charge(
        Receipt $result,
    ): Receipt {
        // Modify output
        return $result->withTax();
    }
}
```

A plugin that needs to know which instance a call ran on marks the first parameter of its `#[Before]` or `#[After]` method with `#[Subject]` (`Marko\Core\Attributes\Subject`), for example `#[After] query(#[Subject] ConnectionInterface $connection, array $result, string $sql, array $bindings = [])`. The subject is the instance the application holds, so calls on it go back through the plugin chain, and a plugin must not call the method it is hooked on. See [Plugins](/docs/concepts/plugins/#receiving-the-intercepted-instance) for details and errors.

Every hook must name a public, non-static method that the target declares, with the same case. The target class is written with its declared case too. Otherwise boot throws a `PluginException` instead of skipping the hook. See [Hooks That Can Never Run](/docs/concepts/plugins/#hooks-that-can-never-run).

#### Plugin order and switches

Several plugins on one method need no configuration. They run by tier (`vendor`, `modules`, `app`), then by module load order, then by full class name. On one object, plugins on its interfaces run before [plugins on its class](/docs/concepts/plugins/#plugins-on-a-class-and-its-interfaces). A module changes the order, or turns a plugin off, with three keys in `module.php`:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\GiftWrap\Plugin\GiftNotePlugin;
use Acme\Inventory\Plugin\ReserveStockPlugin;
use Acme\Loyalty\Plugin\LoyaltyPlugin;
use Acme\Store\Service\OrderService;
use App\Store\Plugin\FraudCheckPlugin;
use Marko\Core\Plugin\OtherPlugins;

return [
    'plugins' => [
        OrderService::class => [
            'place' => [
                // Run order. OtherPlugins::class is where unnamed plugins run
                'before' => [
                    FraudCheckPlugin::class,
                    OtherPlugins::class,
                    ReserveStockPlugin::class,
                ],
                // Off for this method only
                'disabled' => [GiftNotePlugin::class],
            ],
        ],
    ],
    // Off on every method. 'enabledPlugins' turns a plugin back on
    'disabledPlugins' => [LoyaltyPlugin::class],
];
```

| Key | Holds |
|---|---|
| `plugins` | Target => method => `before`, `after`, `disabled`, and `enabled` lists |
| `disabledPlugins` | Plugin classes to turn off everywhere |
| `enabledPlugins` | Plugin classes to turn back on everywhere |

A list from a higher tier replaces a lower one completely. See [Plugin Order](/docs/concepts/plugins/#plugin-order) for all the rules and errors.

To see the plugins on each method, in run order, and which module decided each position:

```bash
marko plugin:list                      # everything
marko plugin:list OrderService         # one class, short or full name
marko plugin:list OrderService::place  # one method
```

See [Listing Plugins](/docs/concepts/plugins/#listing-plugins) for the output.

### Reacting to Events

Decouple "something happened" from "react to it":

```php title="app/account/src/Observer/SendWelcomeEmail.php"
<?php

declare(strict_types=1);

namespace App\Account\Observer;

use App\Account\Event\UserCreatedEvent;
use Marko\Core\Attributes\Observer;
use Marko\Core\Event\Event;

#[Observer(event: UserCreatedEvent::class)]
class SendWelcomeEmail
{
    public function handle(
        UserCreatedEvent $event,
    ): void {
        $user = $event->user;
        // Send email...
    }
}
```

Dispatch events from anywhere:

```php
$this->eventDispatcher->dispatch(new UserCreatedEvent(user: $user));
```

### Creating Modules

Create a directory in `app/` with a `composer.json`:

```
app/
  mymodule/
    composer.json    # Required: name, autoload, and extra.marko.module set to true
    module.php       # Optional: enabled, sequence, bindings, fallbacks, arguments, singletons, boot, shutdown, globalMiddleware, discovery, plugins, disabledPlugins, enabledPlugins
    src/
      MyService.php
```

```json title="app/mymodule/composer.json"
{
    "name": "app/mymodule",
    "autoload": {
        "psr-4": {
            "App\\MyModule\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Modules are discovered automatically. A directory is a module only when its `composer.json` sets `extra.marko.module` to `true`.

A folder in `app/` that has a `src/` directory or a `module.php` but is not registered throws a `ModuleException` that names the folder, instead of being skipped. Either set `extra.marko.module` to `true`, or set it to `false` to say the folder is not a module. A folder with a `package.json` and no `composer.json` or `module.php` is treated as a JavaScript project and left alone. This check covers `app/` only, not `modules/` or `vendor/`, and it runs on live discovery, so a boot from the [discovery cache](#discovery-cache) does not repeat it.

A `composer.json` under `app/` or `modules/` that holds invalid JSON, or JSON that is not an object, also throws a `ModuleException` naming the file and the problem. `vendor/` packages, and `vendor/` or `node_modules/` folders nested in `modules/`, still skip it silently.

Two enabled modules with the same composer name throw a `ModuleException` that names both folders, on live discovery and in `discovery:cache`. A disabled namesake is no conflict, and one folder found twice through a symlink is one module.

Use `module.php` for bindings:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Billing\Payment\PaymentInterface;
use App\Billing\Payment\StripePayment;

return [
    'enabled' => true,
    'bindings' => [
        PaymentInterface::class => StripePayment::class,
    ],
];
```

To change one constructor argument of a class and let the rest autowire, use the `arguments` key, keyed by concrete class and parameter name (see [Argument Substitution](/docs/concepts/dependency-injection/#argument-substitution)):

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\DocsMarkdown\MarkdownRepository;

return [
    'arguments' => [
        MarkdownRepository::class => [
            'docsPath' => __DIR__ . '/docs',
        ],
    ],
];
```

A package that ships a backup implementation for an interface declares it under `fallbacks`, with the same values as `bindings`. The container uses it only when no module binds the interface, and any binding replaces it. See [Fallbacks](/docs/concepts/dependency-injection/#fallbacks).

```php title="module.php"
<?php

declare(strict_types=1);

use App\Billing\Payment\NullPayment;
use App\Billing\Payment\PaymentInterface;

return [
    'fallbacks' => [
        PaymentInterface::class => NullPayment::class,
    ],
];
```

The `boot` callback runs after all module bindings and fallbacks are registered. Parameters are auto-injected from the container — type-hint any registered dependency:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Billing\Payment\PaymentInterface;
use App\Billing\Payment\StripePayment;
use Marko\Errors\Contracts\ErrorHandlerInterface;

return [
    'bindings' => [
        PaymentInterface::class => StripePayment::class,
    ],
    'boot' => function (ErrorHandlerInterface $handler): void {
        $handler->register();
    },
];
```

`module.php` accepts only these keys: `enabled`, `sequence`, `bindings`, `fallbacks`, `singletons`, `boot`, `globalMiddleware`, `discovery`, `shutdown`, `arguments`, [`plugins`, `disabledPlugins`, and `enabledPlugins`](#plugin-order-and-switches). An unknown key, or a value without a key, throws a `ModuleException` that names the file and the key, lists the valid keys and, for a typo, suggests the closest match. A `preferences` key points you to `bindings` and to `#[Preference(replaces: ...)]`. `module.php` is always loaded live, so this also applies when booting from the discovery cache.

Boot callbacks run in module load order. A callback can't see what a module that boots later sets up in its own `boot` callback. To check the finished setup, observe `Marko\Core\Event\ApplicationBooted`. `Application` dispatches it once per boot, on live and cached boots, after every `boot` callback has run:

```php title="app/widgets/src/Observer/CheckWidgetSetup.php"
<?php

declare(strict_types=1);

namespace App\Widgets\Observer;

use Marko\Core\Attributes\Observer;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Event\ApplicationBooted;

#[Observer(event: ApplicationBooted::class)]
readonly class CheckWidgetSetup
{
    public function __construct(
        private CachedDiscovery $cachedDiscovery,
    ) {}

    public function handle(
        ApplicationBooted $event,
    ): void {
        if ($this->cachedDiscovery->isCached()) {
            return; // checked when the discovery cache was compiled
        }

        // validate, and throw a MarkoException naming what is missing
    }
}
```

Under PHP-FPM every request is a boot, so keep these observers cheap. `marko/authorization` uses this event to [check `#[Can]` routes at boot](/docs/packages/authorization/#cost-on-routes-without-can).

#### Shutting down

A `boot` callback that changes process-wide state (pushes a global error or exception handler, opens a resource) has a matching `shutdown` callback that undoes it. `Application::shutdown()` runs every module's `shutdown` callback in reverse module load order, so handlers come off PHP's stacks in the reverse order they went on. Parameters are auto-injected like `boot`'s:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Errors\Contracts\ErrorHandlerInterface;

return [
    'singletons' => [
        ErrorHandlerInterface::class, // shared, so shutdown gets the instance boot registered
    ],
    'boot' => function (ErrorHandlerInterface $handler): void {
        $handler->register();
    },
    'shutdown' => function (ErrorHandlerInterface $handler): void {
        $handler->unregister();
    },
];
```

Call `$app->shutdown()` when the application is done but the PHP process is not. [marko/testing](/docs/packages/testing/#shutdown-after-each-test) does it after every test that booted an application, so the test leaves PHP's error and exception handlers as it found them. A long-running worker can call it before it exits or boots a fresh application. Only the first call does anything. It also removes the [bootstrap error handler](#errors-during-boot) if a failed boot left it installed. Under PHP-FPM there is nothing to call: the process ends with the request.

### Application Environment

`AppEnvironment` is the single answer to "which environment is this application running in?". `Application` registers one shared instance in the container at boot, so any class or boot callback can type-hint it:

```php title="app/reports/src/Service/ReportMailer.php"
<?php

declare(strict_types=1);

namespace App\Reports\Service;

use Marko\Core\Environment\AppEnvironment;

class ReportMailer
{
    public function __construct(
        private AppEnvironment $appEnvironment,
    ) {}

    public function recipients(): array
    {
        return $this->appEnvironment->isProduction()
            ? ['finance@example.com']
            : ['dev@example.com'];
    }
}
```

It reads `MARKO_ENV` first, then `APP_ENV`, from `$_ENV` with a `getenv()` fallback (through [`EnvironmentVariables`](#environmentvariables)), so it works whether or not [marko/env](/docs/packages/env/) is installed and regardless of PHP's `variables_order` setting. Values are compared case-insensitively:

| Method | Returns `true` for |
|---|---|
| `isProduction()` | `production`, `prod`, or no value at all |
| `isDevelopment()` | `development`, `dev`, `local` |
| `isTesting()` | `testing`, `test` |

Any other name (for example `staging`) is none of these. Code that should only act on a disposable environment checks for one by name rather than for the absence of production: [marko/database](/docs/packages/database/#environment-behaviour)'s destructive commands run freely only when `isDevelopment()` or `isTesting()` is true. `name()` returns the trimmed, lowercased value, or `production` when neither variable is set (or both are empty). Defaulting to production means a deployment that forgets to set the environment fails safe instead of exposing development behavior.

### Errors During Boot

[marko/errors-simple](/docs/packages/errors-simple/) registers the error handler from its boot callback, also when [marko/errors-advanced](/docs/packages/errors-advanced/) is installed. The boot callback runs near the end of boot. To cover everything before that (`.env` loading, discovery, `module.php` files, earlier boot callbacks), `Application::initialize()` first installs `Marko\Core\Error\BootstrapErrorHandler`:

- Outside development (including an unset environment) it sets `display_errors` to `0` and answers an uncaught exception with a generic `500`: `Server Error` as plain text, or `{"message":"Server Error"}` when the request wants JSON by the [JSON or HTML](/docs/packages/routing/#json-or-html) rule (a JSON body without an `Accept` preference counts). The full exception, stack trace included, goes to `error_log()`. The context and suggestion of a `MarkoException`, or of any exception that implements [`DetailedExceptionInterface`](#detailedexceptioninterface), are logged too, in every environment. The trace follows `php.ini`: call arguments appear only when `zend.exception_ignore_args` is off, and `#[SensitiveParameter]` arguments are always masked. In production, use `php.ini-production` or set `zend.exception_ignore_args=1`; PHP with no `php.ini` loaded records arguments by default. Mark your own secret parameters with `#[SensitiveParameter]`.
- In development (`development`, `dev`, `local`, including when set only in `.env`) it shows the exception's class and message as plain text (`text/plain`, with `X-Content-Type-Options: nosniff`). If the response had already started, the text is HTML-escaped, because it may land in a page. For a `MarkoException`, or any exception that implements `DetailedExceptionInterface`, it also shows the context and suggestion, as `Context:` and `Suggestion:` lines, or as `context` and `suggestion` keys in JSON. An empty one is left out.
- The process exits with status `255`, so a failed boot in a CLI command or deploy script is still a failure.
- It collects the deprecations raised while it is registered, and passes every error on to the error handler that was active before it. The errors module records them in the [deprecation log](/docs/packages/errors-simple/#deprecation-log) once its own handler has taken over.

The errors module's boot callback removes the bootstrap handler before registering its own, so the two never stack. Without an errors module, `initialize()` removes it once boot succeeds. When boot fails, the handler stays installed so it can handle the uncaught exception. A test that expects `initialize()` to throw and catches the exception removes it with `$app->bootstrapErrorHandler->unregister()`.

### Environment-Specific Bindings

When different environments need different implementations (e.g., a mock service in development vs the real one in production), use the `boot` callback to conditionally override bindings:

```php title="module.php"
<?php

declare(strict_types=1);

use App\Billing\Payment\MockPaymentGateway;
use App\Billing\Payment\PaymentGatewayInterface;
use App\Billing\Payment\StripePaymentGateway;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;

return [
    'bindings' => [
        // Default binding — used in all environments
        PaymentGatewayInterface::class => StripePaymentGateway::class,
    ],
    'boot' => function (ContainerInterface $container, AppEnvironment $appEnvironment): void {
        if ($appEnvironment->isDevelopment()) {
            $container->bind(
                PaymentGatewayInterface::class,
                MockPaymentGateway::class,
            );
        }
    },
];
```

Since boot callbacks run after all static bindings are registered, `$container->bind()` in a boot callback overrides the static binding from the same module. The override is explicit and visible in the module's own `module.php`.

**Use boot callbacks when** you need a completely different implementation class per environment (mock vs real).

**Use config instead when** the difference is just values (API URLs, credentials, feature flags). Keep the same class everywhere and let [config](/docs/packages/config/) drive the behavior:

```php title="config/payments.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'gateway_url' => Env::string('PAYMENT_GATEWAY_URL', 'https://sandbox.stripe.com'),
    'dry_run' => Env::bool('PAYMENT_DRY_RUN', true),
];
```

### Resetting Request-Scoped State in Long-Running Processes

PHP-FPM ends the process after every request, so any state a singleton accumulates disappears automatically. A long-running process --- a worker or event loop that reuses one PHP process across many requests --- has no such reset, so a singleton that caches per-request state (the current session, the authenticated user, a sticky database routing flag) leaks across requests once the process picks up a different user.

Implement `ResettableInterface` on any singleton that holds this kind of state:

```php title="app/web/src/Service/RequestScopedCache.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Core\Contracts\ResettableInterface;

class RequestScopedCache implements ResettableInterface
{
    private array $entries = [];

    public function remember(
        string $key,
        mixed $value,
    ): void {
        $this->entries[$key] = $value;
    }

    public function reset(): void
    {
        $this->entries = [];
    }
}
```

`reset()` must be non-destructive --- it clears the instance's in-memory tracking, not anything persisted. Resetting a session service forgets which session the instance was serving; it does not delete the stored session.

A long-running process discovers what to reset via `Container::resolvedInstances()`, which returns only instances the container has already built --- never triggering resolution --- optionally filtered to those implementing an interface:

```php
use Marko\Core\Contracts\ResettableInterface;

foreach ($container->resolvedInstances(ResettableInterface::class) as $resettable) {
    $resettable->reset();
}
```

`Marko\Core\RequestStateResetter` wraps that loop: `new RequestStateResetter($container)->reset()` resets every resolved `ResettableInterface` instance in ascending binding-id order, and lets a failing `reset()` propagate. Pass instances to `reset(ResettableInterface ...$except)` to leave them alone (matched by identity). A service behind a plugin proxy is left alone when you pass the proxy or any object it wraps. The testing database helpers use this to keep a test transaction open. The RoadRunner worker and the [marko/testing](/docs/packages/testing/) HTTP test client both call it before each request, `queue:work` calls it before each job (and after a failed attempt), and `schedule:work` calls it before each scheduler run.

`resolvedInstances()` is declared on `ContainerInterface` and implemented by `Container`.

Implementors include `Session` ([marko/session](/docs/packages/session/)), `SessionGuard` and `AuthManager` ([marko/authentication](/docs/packages/authentication/)), `CsrfTokenManager` ([marko/security](/docs/packages/security/)), and `ReadWriteConnection` ([marko/database-readwrite](/docs/packages/database-readwrite/)) and the other database connections.

### Registering Console Commands

Mark a class implementing `CommandInterface` with `#[Command]` and it is discovered automatically. Declare every option the command reads: options that take a value in `options`, and value-less boolean options in `flags` so they never swallow the positional argument that follows them:

```php title="app/billing/src/Command/RefundCommand.php"
<?php

declare(strict_types=1);

namespace App\Billing\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'billing:refund', description: 'Refund an order', flags: ['force'], options: ['reason'])]
class RefundCommand implements CommandInterface
{
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $orderId = $input->getArgument(0);           // positional --- options are never included
        $reason = $input->getOption('reason');       // --reason "late" or --reason=late
        $force = $input->hasOption('force');         // declared flag

        // ...

        return 0;
    }
}
```

`marko billing:refund --force 1001 --reason late` and `marko billing:refund 1001 --reason=late --force` are equivalent. Arguments and options can come in any order, `--` ends option parsing, and repeated options are read with `getOptionValues()`. See [marko/cli](/docs/packages/cli/#arguments-and-options) for the full option syntax.

The command runner refuses any option the command does not declare, before the command runs: `marko billing:refund 1001 --forse` throws a `CommandException` naming `--forse` and listing the accepted options, instead of refunding without `--force`. The global flags `--no-interaction` and `--help` are always accepted; `--help` prints the command's help and never runs it. See [Declaring Options and Flags](/docs/packages/cli/#declaring-options-and-flags).

The running command's `Input` and `Output` are also registered in the container, so a console service the command depends on reads the same options and writes to the same stream.

To report a warning without mixing it into the command's regular output, inject `ErrorOutput`. It is an `Output` that writes to STDERR (`new ErrorOutput($stream)` writes elsewhere, which is how tests capture it), so the warning stays visible when STDOUT is piped or captured by a deploy script.

### Asking for Confirmation

Inject `ConfirmationPrompterInterface` to ask the person running the command a yes/no question. The prompter writes the question with a `[y/N]` or `[Y/n]` hint through the command's `Output` and reads the answer from standard input:

```php title="app/billing/src/Command/PurgeCommand.php"
<?php

declare(strict_types=1);

namespace App\Billing\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

#[Command(name: 'billing:purge', description: 'Delete archived invoices', flags: ['force'], destructive: true)]
class PurgeCommand implements CommandInterface
{
    public function __construct(
        private ConfirmationPrompterInterface $confirmationPrompter,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        if (!$input->hasOption('force')) {
            if (!$this->confirmationPrompter->isInteractive()) {
                $output->writeLine('Error: Refusing to purge without confirmation. Re-run with --force.');

                return 1;
            }

            if (!$this->confirmationPrompter->confirm('Delete all archived invoices?')) {
                return 0;
            }
        }

        // ...

        return 0;
    }
}
```

| Answer | Result |
|--------|--------|
| `y`, `yes` (any case) | `true` |
| `n`, `no` (any case) | `false` |
| Empty, end of input, anything else | `$default` (`false` unless you pass `default: true`) |

**`--no-interaction`** is accepted by every command; you don't declare it. When it is passed, `isInteractive()` is `false`, `$input->isInteractive()` is `false`, and `confirm()` asks nothing and returns `$default`. `isInteractive()` is also `false` when standard input is not a terminal (CI, a pipe), although `confirm()` still reads a piped answer such as `echo y | marko billing:purge`.

A command that must not go ahead without a person (a destructive action) checks `isInteractive()` first and refuses loudly with a flag such as `--force`, as above. Mark it `destructive: true` on `#[Command]` too, so callers that run commands for someone else, such as the MCP `run_console_command` tool, refuse it unless explicitly allowed (see [Destructive Commands](/docs/packages/cli/#destructive-commands)). Relying on the default is for optional offers that are safe to skip.

`StdinConfirmationPrompter` is the default implementation, bound by `Application`. Any binding or fallback for `ConfirmationPrompterInterface` in a module's `module.php` replaces it. In tests, use [`FakeConfirmationPrompter`](/docs/packages/testing/#fakeconfirmationprompter) from `marko/testing`.

### Pausing the Current Process

Code that has to wait, such as a cache lock's `block()` retries or the backoff between `transaction()` retries in `marko/database`, sleeps through `Marko\Core\Sleep\SleeperInterface` instead of calling `usleep()` itself. Inject it the same way when your own code waits:

```php title="app/billing/src/Service/GatewayPoller.php"
<?php

declare(strict_types=1);

namespace App\Billing\Service;

use Marko\Core\Sleep\SleeperInterface;

class GatewayPoller
{
    public function __construct(
        private SleeperInterface $sleeper,
    ) {}

    public function waitBeforeRetry(): void
    {
        $this->sleeper->sleep(200); // milliseconds; 0 or less returns at once
    }
}
```

`Marko\Core\Sleep\UsleepSleeper` is the default implementation, bound by `Application`; it blocks the process with `usleep()`. Any binding or fallback for `SleeperInterface` in a module's `module.php` replaces it. In tests, use [`FakeSleeper`](/docs/packages/testing/#fakesleeper) from `marko/testing`, which records each delay instead of sleeping.

### Generating UUIDs

Inject `Marko\Core\Id\UuidGeneratorInterface` when your code needs a unique id, such as an entity key or a reference number:

```php title="app/billing/src/Service/InvoiceFactory.php"
<?php

declare(strict_types=1);

namespace App\Billing\Service;

use App\Billing\Entity\Invoice;
use Marko\Core\Id\UuidGeneratorInterface;

class InvoiceFactory
{
    public function __construct(
        private UuidGeneratorInterface $uuidGenerator,
    ) {}

    public function create(): Invoice
    {
        $invoice = new Invoice();
        $invoice->id = $this->uuidGenerator->generate(); // e.g. 3f2b8c1e-7a4d-4e9b-9c55-0d6f1a2b3c4d

        return $invoice;
    }
}
```

`Marko\Core\Id\RandomUuidGenerator` is the default implementation, bound by `Application`. It returns random version 4 UUIDs. To use another kind, such as time-ordered version 7 UUIDs, bind your own `UuidGeneratorInterface` in your module's `module.php`. These ids then come from it too:

- job ids of the database, Redis and RabbitMQ queue drivers
- ids of stored notifications
- delivery ids of webhooks built with `WebhookPayloadFactory`

The sync queue makes its own job ids, and a `new WebhookPayload(...)` you build yourself gets a random version 4 UUID unless you pass an `id`. In tests, use [`FakeUuidGenerator`](/docs/packages/testing/#fakeuuidgenerator) from `marko/testing`.

A version 4 UUID is an identifier, not a secret. For tokens that grant access, use `bin2hex(random_bytes(32))`.

### Discovery Cache

Without a cache, every boot discovers the application from scratch: it scans every `vendor/*/*` package and parses its `composer.json` to find modules, sorts them by dependency, scans every module PHP file for `#[Preference]`, `#[Plugin]`, `#[Observer]`, `#[Command]` and route attributes, resolves global middleware, and (with `marko/database`) scans for entities. Boot cost grows with every class in the app. Within one boot, the discovery scanners share their work, so each directory is walked once and each file is read once. Nothing is shared between requests, and there is nothing to clear. In production all of this is compiled once into a single PHP file --- the discovery cache --- so a request skips every scan. Development never uses this cache; between requests it keeps only the [class names](#the-development-class-name-store) and the [list of vendor files that can carry an attribute](#the-development-vendor-file-store).

The cache holds:

- the resolved module list, in load order (the `composer.json` fields only --- each `module.php` is still loaded, so its bindings and `boot` closures stay live)
- the winning Preference for each replaced class, plus plugins, observers and commands
- the resolved plugin order, including which plugins are off and who decided it
- the global middleware order
- one section per [discovery contributor](#adding-a-section-to-the-discovery-cache): routes from [`marko/routing`](/docs/packages/routing/#route-cache), entities from [`marko/database`](/docs/packages/database/#entity-discovery-cache), the merged config from [`marko/config`](/docs/packages/config/#config-caching)
- a fingerprint of the installed packages, module directories and root config files, so a stale cache fails loudly

On a cached boot no `vendor/` directory is scanned, no `composer.json` is parsed and no PHP file is tokenized. Controllers and other classes load only when a request needs them.

#### Compiling the cache

```bash
marko discovery:cache
```

Scans all modules, writes the compiled cache, and reports per-section counts:

```
Discovery cache compiled successfully.
Cache path: /var/www/html/storage/cache/discovery.php
preferences: 4
plugins: 12
observers: 7
commands: 9
modules: 31
global middleware: 3
sections: routes (48), entities (12)
skipped files: 1
  /var/www/html/app/blog/src/Plugin/SearchPlugin.php (App\Blog\Plugin\SearchPlugin): missing Marko\Search\Contracts\SearchInterface (marko/search)
```

The `plugins:` count is the number of plugin registrations that are active. A plugin that is off on every method it acts on is not counted. A plugin on a class that a Preference replaces counts twice: once for the class, and once for the replacement.

`discovery:cache` and `discovery:clear` always boot from live discovery, so they work even when the existing cache is stale, corrupt or from an older version.

#### Skipped files

A class file that cannot be loaded because a parent class, interface or trait from a Marko package is missing is an error. The boot stops with a `ModuleException` that names the class, the missing class and the file, in production as well. Install the package, or fix the name if it is a typo.

There is one exception. A module can ship an integration with an optional package. List that package under `suggest` in the module's `composer.json`. When the package is not installed, discovery skips the file and goes on. This is the only case where a file is skipped. A misspelled name, a package the module does not list under `suggest`, and a package that is installed but lacks the class all stop the boot.

The same `suggest` rule covers a class that is only **named**: in the `replaces` of a `#[Preference]`, or as a target or entry in the [plugin keys](#plugin-order-and-switches) of `module.php`. A named class can come from any package whose namespace is its vendor and package name: `Acme\GiftWrap\...` is `acme/gift-wrap` (hyphens and case are ignored). A skipped `module.php` entry is listed with the path of the `module.php`. For the plugin keys, a suggested package that is an enabled module counts as installed.

Every skip can be seen:

- `discovery:cache` lists every skipped file, the class it declares, and the missing class and package.
- `Marko\Core\Discovery\DiscoverySkips::all()` returns the skips recorded in the current process, and `ClassFileParser::skippedFiles()` returns the ones a single parser recorded.

Skipped files are not written to the error log. Check the `discovery:cache` list when a Preference or Plugin seems to have no effect: a skipped class leaves the original implementation in place. For a class file that cannot be loaded, a missing class outside the `Marko\` namespace is not skipped; it throws.

A `#[Preference]` whose `replaces` names a class that does not exist stops the boot and `discovery:cache` with a `PreferenceConflictException`. The class must be autoloadable. The Preference is skipped, and listed by `discovery:cache`, in two cases: the module lists the package of that class under `suggest` and the package is not installed, or the file of the replaced class was skipped itself. A class of a disabled module is fine. A name with a leading backslash is the same class.

#### Missing attribute classes

A Marko attribute whose class does not exist is an error. PHP ignores such an attribute without a word, so a typo or a missing package would go unseen. Discovery looks at every class it loads: the attributes on the class, its methods, their parameters, its properties, and on the traits it uses. A name in the `Marko\` namespace that cannot be loaded stops the boot and `discovery:cache` with a `ModuleException`. There is no exception for an optional or suggested package: install the package, or remove the attribute. (A file that is skipped for a missing parent class, interface or trait is not loaded, so its attributes are not checked.)

A Marko attribute whose `use` line is missing is an error as well. The message gives the exact line to add.

Take a controller that caches a page with `marko/page-cache`:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\PageCache\Attributes\Cacheable;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

class PostController
{
    #[Get('/posts')]
    #[Cacheable(ttlSeconds: 60)]
    public function index(): Response { /* ... */ }
}
```

Without `marko/page-cache` installed, the app does not boot:

```
Attribute class 'Marko\PageCache\Attributes\Cacheable' on method App\Blog\Controller\PostController::index() does not exist
Context: While loading /var/www/html/app/blog/src/Controller/PostController.php
Suggestion: Install the package with: composer require marko/page-cache (a package in require-dev is not there after composer install --no-dev). If the class name is wrong, fix it. Remove the attribute if it is not wanted.
```

A migration is checked the same way, before it runs. If a class attribute such as `#[WithoutTransaction]` has no `use` line, or a misspelled Marko name, the run stops before that migration. For a missing `use` line the error gives the line to add. This holds for data migrations and rollbacks too. Earlier migrations of the same run stay applied.

A missing attribute that is not from Marko, such as one for an IDE or PHPStan, is ignored, as PHP does. Two cases are the exception:

- Controllers: the router needs every attribute class to exist (see [Your Own Attributes](/docs/packages/routing/#your-own-attributes)).
- A method attribute whose name is in a PSR-4 namespace of one of the app's modules stops the boot, also on a class that has no route. Without a `use` line, it is reported when one of the app's own route attributes has that short name, and the error gives the line to add. An attribute from elsewhere is still ignored on classes that are no controllers.

When the check runs:

- On a live boot, which is every request and command in development, and on `discovery:cache` in a deploy.
- A boot from the discovery cache does not check again, except where a package reads class files itself.
- In a deploy, run `marko discovery:cache` after `composer install --no-dev`. That is where the error shows: a package that is only in `require-dev` is not there any more, so move it to `require` when production code uses its attributes. A failed `discovery:cache` leaves the existing cache file as it was.
- In a broken app every `marko` command prints the error and exits with status 1, because the app does not boot. The fix is an edit or `composer require`, and neither boots Marko.

#### Clearing the cache

```bash
marko discovery:clear
```

If the cache file exists but cannot be removed, the command throws a `DiscoveryCacheException` (`notWritable()`) with the operating system's reason, instead of reporting success. A file that is already gone is not an error.

Deletes the compiled cache file, the [development class name store](#the-development-class-name-store), and the [development vendor file store](#the-development-vendor-file-store). Idempotent --- safe to run when none of them exists. A store that exists but cannot be removed throws the same `DiscoveryCacheException`.

#### How boot uses the cache

At boot, `Application::initialize()` reads these environment variables directly from `$_ENV`, falling back to `getenv()` (not via `marko/config`, so the gate works before any config package is loaded):

| Variable | Default | Description |
|---|---|---|
| `MARKO_ENV` / `APP_ENV` | `production` | Application environment, read through [`AppEnvironment`](#application-environment). `development`, `dev`, or `local` disable the cache. `MARKO_ENV` wins when both are set. |
| `DISCOVERY_CACHE_ENABLED` | `true` | `1`, `true`, `yes`, `on` enable; `0`, `false`, `no`, `off`, or empty disable. Case-insensitive and trimmed. Any other value (`enabled`, `ture`) throws `DiscoveryCacheException`. |
| `DISCOVERY_CACHE_PATH` | `storage/cache/discovery.php` | Path to the cache file. Relative paths resolve from the project root; absolute paths are used as-is. The directory must not be shared (see [Cache file security](#cache-file-security)). |

The cache is used when **all three conditions** are true:

1. `DISCOVERY_CACHE_ENABLED` is enabled
2. `AppEnvironment::isDevelopment()` is false (the environment is not `development`, `dev`, or `local`)
3. The cache file exists at `DISCOVERY_CACHE_PATH`

If the cache file is **missing**, boot falls back to a normal full rescan --- no error.

If the cache file is **corrupt, malformed, version-mismatched or stale**, boot throws `DiscoveryCacheException` immediately. There is no silent fallback and the cache is never rebuilt behind your back. Run `marko discovery:cache` to rebuild it, or `marko discovery:clear` to go back to live discovery.

#### Cache file security

The cache file is executable PHP that boot loads with `include`, so whoever can write it can run code in your application. Keep it in a directory that only the application user can write to. The default `storage/cache/` is fine; a shared directory such as `/tmp` is not.

Before including the file, boot checks the file and the directory that holds it. It throws `DiscoveryCacheException` without running the file if either one is:

- **world-writable**, or
- **owned by another user**: the owner must be the user running PHP, or root. This check is skipped on Windows and when the `posix` extension is not loaded.

Run `marko discovery:cache` as the same user that serves the application (for example `sudo -u www-data vendor/bin/marko discovery:cache`), and make sure that user (or root) owns the cache directory. Otherwise the ownership check refuses the file. Temp files written during `discovery:cache` get random names so other users cannot guess them, and are written under a `0077` umask so they are never readable by other users, even briefly.

In a **development** environment (`development`, `dev`, or `local` --- the skeleton ships `APP_ENV=local`) the cache is always bypassed, so adding or editing a module, route, `#[Plugin]`, `#[Observer]`, `#[Preference]`, or `#[Command]` takes effect on the next request without any manual step.

#### The development class name store

Discovery runs live on every development request, but it does not parse unchanged files again to find their class names. Development keeps them in `storage/cache/discovery-development.json`, with the modified time and size of each file.

- A new or edited file is parsed on the next request, and a deleted file is dropped, with no command to run.
- Files inside the project root are stored by their path relative to it, so one project booted under two paths that share `storage/` (PHP in a container at `/var/www`, and `marko` on the host) uses one set of entries. A file outside the root is stored by its absolute path.
- Only class names are stored. Classes are still loaded and reflected live, so attribute edits apply at once, except in a vendor file that is not on the [vendor file list](#the-development-vendor-file-store).
- An edit that keeps both the size and the modified time of a file is not noticed. This matters only when it renames a class; save the file again or run `marko discovery:clear`.
- The file is JSON, never executed, and written atomically. A corrupt or unwritable store never stops a boot: it is reported in the PHP error log, and discovery parses the files live.
- Production boots neither read nor write it.

#### The development vendor file store

Most PHP files in a vendor package carry no attribute, so development does not scan them again on every request. It keeps a second store, `storage/cache/discovery-development-vendor.json`, which lists these PHP files for each scanned directory of a Composer-installed vendor package:

- files that contain `#[`
- files whose class has an attributed method, property, or constant, declared or inherited from a parent class or a trait
- files that were skipped because a [suggested package is missing](#skipped-files)

The first development boot after Composer changes `vendor/` builds the lists and loads every class in those directories. Later boots do not walk, read, or load the unlisted files for attribute discovery. Code that selects classes in another way still scans every file.

- The lists are rebuilt when the content or the modified time of `vendor/composer/installed.json` changes.
- Paths are stored as in the [class name store](#the-development-class-name-store), but two environments share the lists only when both see the same `vendor/` install. A container with its own `vendor/` rebuilds them after each switch, and so do Windows and Linux, because their path separators differ.
- `app/`, `modules/`, and packages that Composer symlinks from a path repository are always scanned live.
- If you edit a file in `vendor/` by hand, changed code in a listed file still runs. A new file, or a file that gains its first attribute, is not noticed until you run `marko discovery:clear`.
- A vendor class whose parent class or trait is in `app/`, `modules/`, or a symlinked package is not checked again when that parent or trait gains its first attribute. Run `marko discovery:clear`.
- `marko discovery:cache` always compiles from a full live scan, also in development. Production boots neither read nor write the store.
- The store is JSON, never included as PHP, and written atomically. A corrupt or unwritable store never stops a boot: it is reported in the PHP error log, and discovery scans live.

A scanner of your own that selects classes by an attribute on the class or one of its members can call `ClassFileParser::findPhpFilesWithAttributes()` to use these lists. A scanner that selects by interface, or by anything other than an attribute, must call `ClassFileParser::findPhpFiles()`, which returns every PHP file.

#### Stale cache detection

The cache stores a fingerprint of:

- the contents of `vendor/composer/installed.json` --- any `composer install`, `update`, `require` or `remove` changes it
- every directory holding a `composer.json` under `modules/` (recursively, stopping at a module) and `app/` (one level), with a hash of that `composer.json`
- every `config/*.php` file in the project root, with a hash of its contents

Each boot recomputes the fingerprint (file hashes plus a directory listing of `modules/`, `app/` and `config/`) and throws a stale `DiscoveryCacheException` when it differs. Each module's `module.php` is loaded on every boot anyway, so a module whose `module.php` now disables it, or changes its `sequence`, `globalMiddleware`, `plugins`, `disabledPlugins`, or `enabledPlugins`, is also reported as stale. An unknown key in a `module.php` throws on a cached boot as well, but the check for an unregistered `app/` folder only runs on live discovery.

The fingerprint does not cover the PHP files inside a module: a new route, plugin, observer, preference, command, entity or config file in an existing module under `modules/` or `app/` is only picked up by recompiling. Enabling a module that was disabled when the cache was compiled is not detected either.

#### Deploying to production

`marko discovery:cache` is a required deploy step. Run it after installing dependencies, every time:

```bash
composer install --no-dev --optimize-autoloader
marko discovery:cache
```

With [`marko/config`](/docs/packages/config/#config-caching) installed, this also compiles your config, so a cached boot reads no config files. Config values, including those read from environment variables through `Env`, are fixed when the cache is built: change an environment variable and the first config read throws a `DiscoveryCacheException` naming it until you run `discovery:cache` again. That includes the variables behind `config/discovery.php` (`MARKO_ENV`, `APP_ENV`, `DISCOVERY_CACHE_ENABLED`, `DISCOVERY_CACHE_PATH`), so a changed `APP_ENV` fails loudly instead of leaving `discovery.environment` stale. `.env` is still loaded on every boot, because the boot gate reads `APP_ENV` and `DISCOVERY_CACHE_ENABLED` from it before the cache is loaded.

The cache file holds resolved config, including secrets, so `discovery:cache` writes it with mode `0600` (readable and writable by its owner only).

Recompiling on every deploy covers new code in existing modules (which the fingerprint cannot see) and framework upgrades that change the cache format: a cache written by an older version fails boot with a version-mismatch `DiscoveryCacheException` rather than loading incomplete data. Module paths are stored relative to the project root, so a cache compiled during a build step stays valid when the build is moved to its final location.

Under a long-running worker such as [`marko/roadrunner`](/docs/packages/roadrunner/) the application boots once per worker, so the cache only shortens worker start-up.

Choose log handlers for the environment before you build the cache: `stream` for containers and PaaS, `file` for servers you SSH into --- see [Logging in Production](/docs/guides/logging/#logging-in-production).

With a view driver installed, run `marko view:cache` after `discovery:cache` and set `view.auto_refresh` to `false` in production --- see [deploying views to production](/docs/packages/view/#deploying-to-production).

#### Adding a section to the discovery cache

A package that runs its own discovery at boot can store the result in the cache. Implement `DiscoveryCacheContributorInterface` and declare the class under the `discovery` key of `module.php`:

```php title="src/Discovery/WidgetCacheContributor.php"
<?php

declare(strict_types=1);

namespace Acme\Widgets\Discovery;

use Acme\Widgets\WidgetScanner;
use Marko\Core\Discovery\DiscoveryCacheContributorInterface;

class WidgetCacheContributor implements DiscoveryCacheContributorInterface
{
    public function __construct(
        private WidgetScanner $widgetScanner,
    ) {}

    public function key(): string
    {
        return 'widgets';
    }

    public function compile(array $modules): array
    {
        return $this->widgetScanner->scan($modules); // scalars, null and arrays only
    }
}
```

```php title="module.php"
<?php

declare(strict_types=1);

use Acme\Widgets\Discovery\WidgetCacheContributor;
use Acme\Widgets\WidgetRegistry;
use Acme\Widgets\WidgetScanner;
use Marko\Core\Discovery\CachedDiscovery;

return [
    'discovery' => [WidgetCacheContributor::class],
    'boot' => function (CachedDiscovery $cachedDiscovery, WidgetScanner $widgetScanner, WidgetRegistry $widgetRegistry): void {
        $widgets = $cachedDiscovery->section('widgets') ?? $widgetScanner->scan(/* ... */);
        $widgetRegistry->register($widgets);
    },
];
```

`discovery:cache` resolves each contributor through the container and stores its result under `key()`. At boot, `Marko\Core\Discovery\CachedDiscovery::section()` returns `null` when the boot did not use the cache (run your own discovery) and the stored array when it did. A contributor class that does not exist or does not implement the interface, two contributors with the same key, or data that `var_export()` cannot write as plain arrays (objects, closures) fails `discovery:cache` with a `DiscoveryCacheException`.

#### Configuration via `marko/config`

When `marko/config` is installed, the same keys are available as a config file:

```php title="config/discovery.php"
<?php

declare(strict_types=1);

use Marko\Core\Discovery\DiscoveryEnvironment;

$discoveryEnvironment = new DiscoveryEnvironment();

return [
    'enabled' => $discoveryEnvironment->enabled(),
    'environment' => $discoveryEnvironment->environment(),
    'cache_path' => $discoveryEnvironment->cachePath(),
];
```

The core-owned `config/discovery.php` is shipped with `marko/core` and mirrors the boot gate by delegating to `DiscoveryEnvironment`, the single parser for these variables. `enabled` follows `DISCOVERY_CACHE_ENABLED` with the strict values above, `environment` follows `MARKO_ENV` then `APP_ENV` (lowercased, default `production`), and `cache_path` follows `DISCOVERY_CACHE_PATH`. An invalid `DISCOVERY_CACHE_ENABLED` value fails here the same way it fails at boot. The boot gate reads `DiscoveryEnvironment` directly and does not depend on `marko/config`. `DiscoveryEnvironment` reads through [`EnvironmentVariables`](#environmentvariables), so when `discovery:cache` compiles your config, the variables it read are recorded with the rest and changing one afterwards makes the next config read on a cached boot fail, naming the variable (never its value).

#### Not the same as the code index

Marko has **two separate caches** that are easy to confuse --- different files, different commands, different consumers:

| Cache | File | Built by | Consumed by | Rebuild when |
|---|---|---|---|---|
| **Discovery cache** | `storage/cache/discovery.php` | `marko discovery:cache` | the **running app** at boot | every deploy to a non-`development` environment |
| **Code index** | `.marko/index.cache` | `marko indexer:rebuild` | **MCP / LSP tooling** ([`marko/codeindexer`](/docs/packages/codeindexer/)) | the AI tools show stale or missing symbols |

The discovery cache makes the **app** boot faster in production. The code index lets **AI tooling** answer questions about your code. Rebuilding one has no effect on the other.


### Throwing Rich Exceptions

Include context and fix suggestions:

```php
use Marko\Core\Exceptions\MarkoException;

throw new MarkoException(
    message: 'Payment failed',
    context: 'Processing order #12345',
    suggestion: 'Check that the API key is configured in .env',
);
```

An exception that must extend another class implements `DetailedExceptionInterface` (`getContext()` and `getSuggestion()`) to get the same output. See [DetailedExceptionInterface](#detailedexceptioninterface).

### Unsupported Features

A driver that cannot do what its interface declares throws `UnsupportedFeatureException::forDriver()`, or a package subclass that also implements `UnsupportedFeatureExceptionInterface`. Both expose `getFeature()`, `getDriver()`, `getContext()` and `getSuggestion()`:

```php
use Marko\Core\Exceptions\UnsupportedFeatureException;

throw UnsupportedFeatureException::forDriver(
    feature: 'Object containment in whereJsonContains()',
    driver: 'SQLite',
    suggestion: 'Use a scalar or list needle',
);
```

See [Modularity](/docs/concepts/modularity/#unsupported-features) for the rules.

### Capturing PHP Warning Reasons

Many PHP functions (`mkdir()`, `rename()`, `file_put_contents()`, `stream_socket_client()`, `unserialize()`) report failure by returning `false` and raising a warning that holds the only explanation. Don't hide that warning with `@`. Run the call through `Marko\Core\Support\ErrorCapture::run()`, which captures the message instead of emitting it, and put the reason into your exception:

```php
use Marko\Core\Support\ErrorCapture;

if (!ErrorCapture::run($reason, fn (): bool => rename($tmp, $path))) {
    throw ExportException::notWritable($path, $reason); // e.g. "rename(...): Permission denied"
}
```

`run()` returns the call's result and sets `$reason` to the message, or to `null` when nothing was raised. When the call raises several messages, they're joined with `; `. It always restores the previous error handler, even if the call throws. It captures every error level, so wrap only the one call that can fail.

### Stream Contexts for File Calls

`ErrorCapture` can't help every call, and for calls that take a stream context there is a better tool. Pass a context from `Marko\Core\Support\StreamContext` and PHP reports the failure as an exception, or stays quiet, with no warning. `file_get_contents()`, `file_put_contents()`, `fopen()`, `unlink()`, `mkdir()`, `rmdir()`, `rename()`, `copy()` and `scandir()` all take one. Calls with no context parameter (`chmod()`, `flock()`, `ftruncate()`, `move_uploaded_file()`) still use `ErrorCapture`.

`StreamContext` has four static methods:

| Method | What it does |
|--------|--------------|
| `throwing()` | Returns a new context that makes a failed call throw a `StreamException` |
| `silent()` | Returns a new context that makes a failed call return `false` and raise nothing |
| `reason(StreamException $e)` | Returns the messages of the exception as one string, joined with `; ` |
| `lastReason()` | Returns the messages of the last stream errors, or `null` when there are none |

Use `throwing()` when a failure is an error. Catch the `StreamException`, and keep it as the `previous` of your exception:

```php
use Marko\Core\Support\StreamContext;
use StreamException;

try {
    $contents = file_get_contents($path, context: StreamContext::throwing());
} catch (StreamException $e) {
    throw ExportException::unreadable($path, StreamContext::reason($e), $e);
}
```

Use `silent()` when a failure is expected, such as removing a temporary file that may already be gone:

```php
use Marko\Core\Support\StreamContext;

unlink($tempPath, StreamContext::silent());
```

`scandir()` is an exception: with `silent()` it still raises a plain warning of its own when the directory can't be opened, so use `throwing()` for it.

Always create a fresh context for each call. Some failures that happen after the file is open, such as a full disk, return `false` without throwing, so keep the `=== false` check after the call and use `StreamContext::lastReason()` for the message. Read `lastReason()` before the next `throwing()` or `silent()` call, because both clear the stored errors.

`file_put_contents()` needs both tools. When it writes only part of the data, PHP also raises a plain warning that no stream context stops. Run it through `ErrorCapture` with the context inside:

```php
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use StreamException;

try {
    $written = ErrorCapture::run(
        $warning,
        fn (): int|false => file_put_contents($path, $contents, context: StreamContext::throwing()),
    );
} catch (StreamException $e) {
    throw ExportException::notWritable($path, StreamContext::reason($e), $e);
}

if ($written === false) {
    throw ExportException::notWritable($path, StreamContext::lastReason() ?? $warning);
}
```

### Unreadable Source Files

Discovery reads every module source file, `composer.json` and the modules directory. If one of these exists but can't be read, discovery throws a `ModuleException` that names the path and the reason, with the `StreamException` as `previous`. Skipping it would hide a plugin, observer or preference that is never registered. A `composer.json` with invalid JSON under `app/` or `modules/` throws too (see [Creating Modules](#creating-modules)).

A file that is gone is not an error. A dangling symlink, such as an editor lock file in `src/`, or a file removed by a deploy after the directory was listed, is still skipped.

### Resolving Paths Against the Project Root

Resolve a configured path with `ProjectPaths::resolve()`, never against `getcwd()`: FPM, CGI and mod_php `chdir` into `public/` before running the front controller. Absolute paths come back unchanged; relative paths are joined onto the project root.

```php
use Marko\Core\Path\ProjectPaths;

$paths->resolve('storage/views');   // "/srv/app/storage/views"
$paths->resolve('/var/cache/views'); // unchanged
$paths->resolve('C:\\cache\\views');  // unchanged

ProjectPaths::isAbsolute('\\\\server\\share'); // true
```

`isAbsolute()` recognizes Unix paths (`/var/cache`), Windows drive paths (`C:\cache` or `C:/cache`) and UNC paths (`\\server\share`) on every OS. A drive-relative path such as `C:cache` is not absolute.

Every framework setting that takes a filesystem path resolves it this way, including `DISCOVERY_CACHE_PATH`, the session, debugbar, page-cache and queue restart-signal paths, the compiled-template cache directory and `rr:serve --config`.

### Checking for the Public Directory

A setting that writes files (logs, sessions) must not point into `public/`, where the web server would serve them. `isInsidePublicDirectory()` takes the raw, unresolved configured path, resolves it against the project root and answers whether it is `public/` itself or inside it. The check is lexical: `.`, `..` and duplicate slashes are collapsed without touching the filesystem, so it works before the directory exists, and it does not follow symlinks. A path containing `://` (a stream wrapper) is never reported as inside.

```php
$paths->isInsidePublicDirectory('public/logs');          // true
$paths->isInsidePublicDirectory('./public/../public/x'); // true
$paths->isInsidePublicDirectory('publicity/logs');       // false
$paths->isInsidePublicDirectory('storage/logs');         // false

$paths->publicDirectory(); // "/srv/app/public"

ProjectPaths::normalize('/srv//app/./storage/../logs'); // "/srv/app/logs"
```

`publicDirectory()` returns the normalized public directory, for error messages. `normalize()` is for lexical comparison only: it always prepends `/` and does not handle backslashes, so never use its result to open a file.

### Naming the Bound Driver

A driver package is chosen by installing it, so a status command should report the class that is really bound. `DriverInspector::inspect()` takes the driver object and returns a `BoundDriver` with the real class and the package that ships it. It unwraps plugin interceptors first. When a Preference replaced the driver, it names the replacement.

```php
use Marko\Core\Module\DriverInspector;

$driver = $this->driverInspector->inspect($this->cache);

$output->writeLine($driver->label()); // "marko/cache-file (Marko\Cache\File\Driver\FileCacheDriver)"
```

`$package` is `null` when no module owns the class, such as an anonymous class or a closure binding that returns one. `label()` then prints the class name alone.

### Working with Durations

`Marko\Core\Time\Durations` is a static helper around PHP 8.6's `Time\Duration`. It builds a `Duration` from a configured integer, converts one back to the unit a backend needs, and does date arithmetic with it. Every method that rejects a negative value throws `Marko\Core\Exceptions\InvalidDurationException`, a `MarkoException` with a context and suggestion.

```php
use DateTimeImmutable;
use Marko\Core\Time\Durations;
use Time\Duration;

// Build from a config value; $source names the key in the error message
$ttl = Durations::ofSeconds($config->getInt('cache.default_ttl'), 'cache.default_ttl');

Durations::toSeconds(Duration::fromMilliseconds(1200));      // 2 (a fraction rounds up)
Durations::toMilliseconds(Duration::fromSeconds(3));         // 3000
Durations::toFloatSeconds(Duration::fromMilliseconds(1500)); // 1.5

$expiresAt = Durations::after(new DateTimeImmutable('2026-01-01 12:00:00 UTC'), Duration::fromHours(1));
$elapsed = Durations::between($startedAt, $finishedAt);
echo Durations::describe(Duration::fromMilliseconds(1500));  // "1.5 seconds"
```

| Method | Description |
|--------|-------------|
| `ofSeconds(int $seconds, string $source): Duration` | Build from whole seconds. Throws `InvalidDurationException` for a negative or unrepresentable value |
| `ofMinutes(int $minutes, string $source): Duration` | Build from whole minutes, with the same errors |
| `toSeconds(Duration $duration): int` | Whole seconds, rounded up. Throws for a negative duration |
| `toMilliseconds(Duration $duration): int` | Whole milliseconds, rounded up. Throws for a negative duration |
| `toFloatSeconds(Duration $duration): float` | Seconds with the fraction. Throws for a negative duration |
| `after(DateTimeImmutable $instant, Duration $duration): DateTimeImmutable` | The instant a duration later. Throws for a negative duration |
| `before(DateTimeImmutable $instant, Duration $duration): DateTimeImmutable` | The instant a duration earlier. Throws for a negative duration |
| `between(DateTimeImmutable $from, DateTimeImmutable $to): Duration` | The time from `$from` to `$to`, never negative: a `$to` before `$from` gives a zero duration |
| `describe(Duration $duration): string` | Plain text such as `1 second` or `2.5 seconds`, for error messages |

A `Duration` cannot be a constant expression, so it cannot be an attribute argument, a parameter default or a property default. Take it as a constructor argument or build it in a method body.

### Encoding JSON for Clients

`JsonEncoder::encode()` is `json_encode()` with three differences: it writes every `DateTimeInterface` as an RFC 3339 string instead of PHP's `{"date", "timezone_type", "timezone"}`, it writes a URI as its string, and it always throws a `JsonException` on failure, including for an object that JSON would write as `{}` and lose its data. Marko uses it wherever it turns your values into JSON for a client or another system, so you only need it when you encode such JSON yourself, for example for a pub/sub message that a browser reads:

```php
use Marko\Core\Support\JsonEncoder;

JsonEncoder::encode(['id' => 7, 'at' => new DateTimeImmutable('2026-12-18 09:30:00 America/New_York')]);
// {"id":7,"at":"2026-12-18T09:30:00-05:00"}

JsonEncoder::encode($data, JSON_UNESCAPED_SLASHES); // the json_encode() flags
```

`JsonEncoder::normalize()` returns the value with its dates and URIs replaced, for code that passes it to another JSON encoder. It throws the same exceptions as `encode()`. Neither method changes the arrays and objects you pass in. An object that implements `JsonSerializable` keeps the form it chose. A property marked [`#[Hidden]`](#hidden-properties) is left out.

#### Objects That Cannot Be Written

JSON writes an object as its public properties. When an object can hold data that JSON would drop, `JsonEncoder` throws `Marko\Core\Exceptions\UnencodableValueException` instead of writing `{}`. It checks every level. The message names the class and where it is in the value:

```
Closure cannot be written as JSON, at account.tags[2].link
```

The exception extends `JsonException`, so `catch (JsonException)` still works. It also has `getContext()` and `getSuggestion()`. `Response::json()`, Inertia props, server-sent events, broadcasts, webhooks and the HTTP client's `json` option all use `JsonEncoder`, so they throw it too.

| Throws | Stays `{}` |
|--------|------------|
| A closure, a generator or another iterator | `stdClass` |
| An exception | An empty `ArrayObject` |
| `SplObjectStorage`, `WeakMap` and other engine objects that show nothing in JSON | A class without properties |
| A class whose properties are all private or protected, even when they are empty | An object whose public properties are not set yet, such as an entity with nothing loaded |
| | A class with `#[AllowDynamicProperties]` |

A class whose properties are all private or protected fails because of its class, not its data, so it fails in development too. A class with both public and private properties writes only the public ones. A class that implements `JsonSerializable` writes what its `jsonSerialize()` returns. An object whose `jsonSerialize()` returns the object itself is checked like any other object, so one with only private state throws. An object whose only public properties are [hidden](#hidden-properties) stays `{}`.

To fix it:

- For a closure, call it and pass the result.
- For a generator or iterator, use `iterator_to_array()`.
- For your own class, implement `JsonSerializable`, make the properties public, or pass an array.

```php title="app/billing/src/Money.php"
<?php

declare(strict_types=1);

namespace App\Billing;

use JsonSerializable;

readonly class Money implements JsonSerializable
{
    public function __construct(
        private int $cents,
        private string $currency,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function jsonSerialize(): array
    {
        return [
            'cents' => $this->cents,
            'currency' => $this->currency,
        ];
    }
}
```

A `Uri\Rfc3986\Uri` is written with `toRawString()`, so its case and percent-encoding stay as they are; an IPv6 host is written in its long form. A `Uri\WhatWg\Url` is written with `toAsciiString()`. A user name and password in the URI are part of that string. `Time\Duration`, `BcMath\Number`, `DateInterval` and `DateTimeZone` are written as their fields, as `json_encode()` does. Convert them yourself, for example `(string) $number`.

Plain `json_encode()` has none of these checks. It leaves out a hidden property only for a class that implements `JsonSerializable` as shown below, and for every entity.

Use plain `json_encode()` for JSON that your app stores and reads back itself, such as a JSON column or a cache entry, so that its format does not change. See [Dates in JSON](/docs/packages/routing/#dates-in-json).

#### Hidden Properties

`#[Hidden]` on a public property leaves it out wherever its object is written as JSON:

```php title="app/account/src/Entity/Invitation.php"
<?php

declare(strict_types=1);

namespace App\Account\Entity;

use Marko\Core\Attributes\Hidden;

class Invitation
{
    public function __construct(
        public string $email,
        #[Hidden] public string $token,
    ) {}
}
```

`JsonEncoder`, and so `Response::json()`, Inertia props, server-sent events, broadcasts and webhooks, writes an `Invitation` as `{"email":"ada@example.com"}`. Plain `json_encode()` honours the attribute only when the class implements `JsonSerializable`:

```php title="app/account/src/Entity/Invitation.php"
<?php

declare(strict_types=1);

namespace App\Account\Entity;

use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Support\HiddenProperties;

class Invitation implements JsonSerializable
{
    public function __construct(
        public string $email,
        #[Hidden] public string $token,
    ) {}

    public function jsonSerialize(): mixed
    {
        return HiddenProperties::omit($this);
    }
}
```

Every `Entity` already does this. `HiddenProperties::of($class)` returns the names of the hidden properties.

- **Nothing else changes.** The property is read, saved and compared as before. `serialize()` keeps it, so queue payloads, cache entries and sessions still hold the value.
- **Your own `jsonSerialize()` is not filtered.** It can return the value on purpose. So can an [API resource](/docs/packages/api/), which reads the property itself.
- **A subclass keeps it hidden**, also when it redeclares the property without the attribute, and for a Preference.
- **Only public properties.** `#[Hidden]` on a private, protected or static property throws `HiddenPropertyException`, because JSON never holds those. So does `#[Hidden]` without `use Marko\Core\Attributes\Hidden;`. For an entity it is thrown when its metadata is parsed, for other objects on the first encoding.
- **Logs.** A hidden property is left out of the log context too. See [Context Normalization](/docs/packages/log/#context-normalization).
- **`#[Encrypted]`** says how a value is stored, not who may see it. Add `#[Hidden]` as well to keep the decrypted value out of JSON.
- **Not covered:** `print_r()` and `var_dump()`.

See [Hidden Properties](/docs/packages/database/#hidden-properties) for entities.

### Reading a URL

`UriReader::read()` reads a URL into a `Uri\Rfc3986\Uri`. The host is read strictly by RFC 3986. The path and query are read loosely, so a space or a non-ASCII byte there is accepted. It returns `null` for a control character, a host part that is not valid, or a port above 65535 or longer than five digits. Use it to read a URL, never to decide whether a URL is safe to fetch.

```php
use Marko\Core\Support\UriReader;

$uri = UriReader::read('https://example.com:8443/a b?x=1');

$uri?->getHost(); // "example.com"
$uri?->getPort(); // 8443

UriReader::read('https://example.com:99999/'); // null
```

`UriReader::origin()` returns the origin of a URL: `scheme://host[:port]`, with the scheme and host in lower case and without the default port of `http` (80) or `https` (443). It returns `null` when `read()` cannot read the URL, or when the URL has no scheme or no host. Use it to add a configured URL to a `Content-Security-Policy`, or to compare one with an `Origin` header.

```php
use Marko\Core\Support\UriReader;

UriReader::origin('HTTPS://CDN.Example.com:443/assets?v=1'); // "https://cdn.example.com"
UriReader::origin('http://localhost:9000/bucket');           // "http://localhost:9000"
UriReader::origin('cdn.example.com');                        // null: no scheme
```

## API Reference

### Attributes

```php
#[Preference(replaces: ClassName::class)]      // Replace a class globally
#[Plugin(target: ClassName::class)]            // Mark class as plugin
#[Before]                                       // Run before target method
#[After]                                        // Run after target method
#[Hidden]                                       // On a public property: leave it out of JSON
#[Subject]                                      // On the first parameter of a #[Before]/#[After] method: receive the intercepted instance
#[Observer(event: EventClass::class)]           // React to events (synchronous)
#[Observer(event: EventClass::class, async: true)] // Queue it (needs marko/queue; throws EventException without it)
#[Command(name: 'cmd:name', description: '', aliases: [], flags: [], options: [])] // Register CLI command; flags never take a value, options do; any other option is refused
#[Command(name: 'cmd:wipe', destructive: true)]  // Changes or deletes stored state (MCP refuses it by default)
```

### Container

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Psr\Container\ContainerInterface;

interface ContainerInterface extends PsrContainerInterface
{
    public function get(string $id): mixed;
    public function has(string $id): bool;
    public function bind(
        string $interface,
        string|Closure $implementation,
    ): void;
    public function singleton(string $id): void;
    public function instance(
        string $id,
        object $instance,
    ): void;
    public function call(
        Closure $callable,
        array $arguments = [],
    ): mixed;
    public function resolvedInstances(?string $interface = null): array;
}
```

`call()` invokes a closure. A parameter named in `$arguments` gets that value as it is, and the container resolves the others from their types. A nullable class type is `null` when the container does not have it, and a builtin type uses its default. An enum, or a class with a non-public constructor, also uses its default when nothing provides it. A builtin with no default, or a name in `$arguments` that is not a parameter, throws a `BindingException`. The queue [calls a job's `handle()` this way](/docs/packages/queue/#jobs-that-need-container-services).

`has()` tells whether `get()` would find an entry: a registered instance, a binding, a fallback or an existing class, after Preferences are applied. So it is also `true` for an interface that only has a pre-built instance or a fallback. An enum counts only when an instance or a binding provides it, so `has()` is `false` for an enum nothing provides.

`resolvedInstances()` returns only instances already built, optionally filtered to those implementing `$interface`, and never triggers resolution as a side effect. See [Resetting Request-Scoped State](#resetting-request-scoped-state-in-long-running-processes) above.

The `Container` class (not `ContainerInterface`) also has `swap(string $id, object $instance): Closure`. It replaces the entry for `$id` and returns a closure that puts the container's instances back as they were. `marko/testing` uses it to [replace a service for one test](/docs/packages/testing/#replacing-a-service-for-one-test). Only the instances are stored: bindings and constructor arguments set during the swap stay, and a singleton that was already built keeps the object it got before the swap. Running the closure also drops what `instance()` registered, and what was first resolved, during the swap. With nested swaps, run the closures newest first.

`Application::initialize()` takes an optional `?Closure $configure`. It is called with the container once the container is wired, before commands and routes are discovered and before any module `boot` callback, for live and cached boots alike. `CommandRegistry`, `Router`, `RouteCollection` and `ActiveRequest` are not registered yet, so it must not resolve a service that needs them. `marko/testing` uses it to set test keys and per-worker databases.

### ObjectFactoryInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Container;

interface ObjectFactoryInterface
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $arguments
     * @return T
     */
    public function make(
        string $class,
        array $arguments = [],
    ): object;
}
```

`make()` builds a new instance of `$class` with constructor values you pass by parameter name. Preferences, plugins and `arguments` apply as for `get()`, so a factory that knows a value only at runtime can use it instead of `new`. `Container` implements it and the application registers the container under it, so inject it like any service. See [Building Objects with Runtime Values](/docs/concepts/dependency-injection/#building-objects-with-runtime-values).

### BuildsInstanceInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Marko\Core\Container\ContainerInterface;

interface BuildsInstanceInterface
{
    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function build(
        string $class,
        ContainerInterface $container,
    ): object;
}
```

Implement it on a PHP attribute and put the attribute on a class, and the container builds that class by calling `build()` instead of autowiring its constructor. `marko/config` uses it for [`#[ConfigSection]`](/docs/packages/config/#typed-config-objects). The container looks at the class that is finally built, after Preferences and bindings, and only at attributes on the class itself: PHP does not inherit class attributes, so a subclass repeats the attribute. `$class` is that class, which may be a Preference's replacement and not the one that was requested.

A `get()` shares the result, as for a singleton. The attribute never receives constructor values, so `arguments` in `module.php` and values passed to `make()` for such a class throw an `ArgumentException`. Plugins apply to the result as usual. See [Resolution Order](/docs/concepts/dependency-injection/#resolution-order).

### Console

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Command;

interface ConfirmationPrompterInterface
{
    public function isInteractive(): bool;
    public function confirm(
        string $question,
        bool $default = false,
    ): bool;
}

readonly class Input
{
    public const string NO_INTERACTION = 'no-interaction';
    public const string HELP = 'help';
    public const array GLOBAL_FLAGS = [self::NO_INTERACTION, self::HELP]; // accepted by every command

    public function isInteractive(): bool; // false when --no-interaction is passed
    public function optionNames(): array; // list<string>: names of the given options ('queue' for --queue)
    public function undeclaredOptions(array $acceptedNames): array; // list<string>: given options not accepted, as typed
    // getCommand(), getArguments(), getArgument(), hasOption(), getOption(), getOptionValues(), withFlags()
}
```

`StdinConfirmationPrompter(Input $input, Output $output, mixed $stream = null)` is the default binding for `ConfirmationPrompterInterface`. See [Asking for Confirmation](#asking-for-confirmation) above.

### AppEnvironment

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Environment;

class AppEnvironment
{
    public function __construct(?array $variables = null);

    public function name(): string;
    public function isProduction(): bool;
    public function isDevelopment(): bool;
    public function isTesting(): bool;
}
```

Registered as a shared container instance by `Application`. Pass `$variables` (for example `['APP_ENV' => 'local']`) to read from that array only, instead of the real environment --- useful in tests. See [Application Environment](#application-environment) above.

### ProjectPaths

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Path;

readonly class ProjectPaths
{
    public string $base;
    public string $vendor;
    public string $modules;
    public string $app;
    public string $config;
    public string $database;

    public function __construct(?string $basePath = null);

    public function resolve(string $path): string;
    public static function isAbsolute(string $path): bool;
}
```

`$base` defaults to `getcwd()`. See [Resolving Paths Against the Project Root](#resolving-paths-against-the-project-root) above.

### DriverInspector

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Module;

readonly class DriverInspector
{
    public function __construct(ModuleRepositoryInterface $moduleRepository);

    public function inspect(object $driver): BoundDriver;
}

readonly class BoundDriver
{
    public string $class;
    public ?string $package;

    public function label(): string;
}
```

`inspect()` unwraps plugin interceptors and finds the module whose PSR-4 prefix is the longest match for the class. `label()` returns `package (class)`, or the class alone when `$package` is `null`. See [Naming the Bound Driver](#naming-the-bound-driver) above.

### EnvironmentVariables

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Environment;

class EnvironmentVariables
{
    public static function read(string $name): ?string;
    public static function record(string $name): void;
    public static function startRecording(): void;
    public static function stopRecording(): array;
    public static function isRecording(): bool;
    public static function valueHashes(array $names): array;
}
```

The single raw reader for environment variables: `read()` returns the `$_ENV` value (when scalar), then the `getenv()` value, or `null` when the variable is unset or its name starts with `HTTP_` (a request header can set such a name). `AppEnvironment` and `DiscoveryEnvironment` read through it, and [`Env`](/docs/packages/config/#environment-variables) reports its reads with `record()`. Between `startRecording()` and `stopRecording()` every name read is recorded; `stopRecording()` returns them once each, in first-read order. Starting twice, or stopping without starting, throws `EnvironmentException`. `valueHashes()` returns a hash of each variable's current value keyed by name (an empty value hashes differently from an unset one) and is not recorded. The [config cache](/docs/packages/config/#config-caching) uses these to detect environment changes on a cached boot. The methods are static because the readers are created inside config files, before the container exists.

### LoggedExceptions

```php
use Marko\Core\Error\LoggedExceptions;

public function add(Throwable $throwable): void;
public function has(Throwable $throwable): bool;
public function reset(): void;
```

The exceptions of the current request that are already written to a log. One instance is shared by the whole application. It keeps one exception from being logged twice: the [log reporter](/docs/packages/log/#unexpected-exceptions) adds what it logged, and the [RoadRunner worker](/docs/packages/roadrunner/) skips what is in there. Code of your own that writes an exception to a log and throws it again can add it too, so Marko does not log it a second time:

```php
$this->logger->error('Import failed', ['exception' => $exception]);
$this->loggedExceptions->add($exception);

throw $exception;
```

Add an exception only when it is in a log. A report to another service does not count.

### Contracts

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Contracts;

interface ResettableInterface
{
    public function reset(): void;
}
```

Implemented by services that hold request-scoped state which must be cleared between requests in a long-running process. See [Resetting Request-Scoped State](#resetting-request-scoped-state-in-long-running-processes) above.

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Contracts;

interface UploadedFileInterface
{
    public function clientFilename(): string;
    public function clientMediaType(): string;
    public function size(): int;
    public function error(): int;
    public function isValid(): bool;
    public function isMoved(): bool;
    public function moveTo(string $targetPath): void;
    public function stream(): mixed; // resource
    public function contents(): string;
    public function mimeType(): string;
    public function guessExtension(): ?string;
}
```

A file uploaded with a request. [`marko/routing`](/docs/packages/routing/#uploadedfile) implements it as `Marko\Routing\Http\UploadedFile`; packages that only inspect uploads, such as the [file rules in `marko/validation`](/docs/packages/validation/#validating-file-uploads), depend on this contract instead of on routing. Methods that read or move the file throw a `MarkoException` subclass when the upload failed or was moved.

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Sleep;

interface SleeperInterface
{
    public function sleep(int $milliseconds): void;
}
```

`Marko\Core\Sleep\SleeperInterface` pauses the current process. `Application` binds it to `Marko\Core\Sleep\UsleepSleeper`. See [Pausing the Current Process](#pausing-the-current-process) above.

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Id;

interface UuidGeneratorInterface
{
    public function generate(): string;
}
```

`Marko\Core\Id\UuidGeneratorInterface` returns an RFC 9562 UUID in lowercase 8-4-4-4-12 hex form. `Application` binds it to `Marko\Core\Id\RandomUuidGenerator` (version 4). See [Generating UUIDs](#generating-uuids) above.

### Events

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Event;

interface EventDispatcherInterface
{
    public function dispatch(Event $event): void;
}
```

`Marko\Core\Event\ApplicationBooted` is the one event core dispatches itself: once per boot, after every module `boot` callback. It carries no data. See [Creating Modules](#creating-modules).

### MarkoException

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Exception;
use Throwable;

class MarkoException extends Exception implements DetailedExceptionInterface
{
    public function __construct(
        string $message,
        string $context = '',
        string $suggestion = '',
        int $code = 0,
        ?Throwable $previous = null,
    );

    public function getContext(): string;
    public function getSuggestion(): string;

    // Install hints: the package a Marko class name most likely comes from
    public static function inferPackageName(string $className): ?string;     // Marko\Cache\Redis\Driver\RedisCacheDriver → marko/cache-redis
    public static function inferBasePackageName(string $className): ?string; // Marko\Cache\Redis\Driver\RedisCacheDriver → marko/cache
}
```

### DetailedExceptionInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Throwable;

interface DetailedExceptionInterface extends Throwable
{
    public function getContext(): string;
    public function getSuggestion(): string;
}
```

`MarkoException` implements it. An exception that has to extend another class, such as `JsonException`, can implement it too. The error page, error reports and logs then show its context and suggestion like those of a `MarkoException`. `UnencodableValueException` is one such exception.

### UnencodableValueException

```php
use Marko\Core\Exceptions\UnencodableValueException;
```

Thrown by `JsonEncoder` for an object that JSON would write as `{}` although it can hold data. It extends `JsonException` and implements `DetailedExceptionInterface`. The message names the class and the path in the value. See [Objects That Cannot Be Written](#objects-that-cannot-be-written).

### HiddenPropertyException

```php
use Marko\Core\Exceptions\HiddenPropertyException;
```

Thrown for `#[Hidden]` on a private, protected or static property, and for `#[Hidden]` without its import. It extends `JsonException` and implements `DetailedExceptionInterface`, so `catch (JsonException)` catches it and the error page shows its context and suggestion. See [Hidden Properties](#hidden-properties).

### ArgumentException

```php
use Marko\Core\Exceptions\ArgumentException;
```

Thrown when a module's `arguments` entry is invalid: the wrong shape, a key that is an interface or a class bound to another class, an unknown or variadic constructor parameter, a value that doesn't fit the parameter's type, or a union, `mixed` or untyped parameter given a non-closure value. Every message names the module or class and the parameter, with a suggestion. Validated at the end of boot and again when the class is resolved. See [Argument Substitution](/docs/concepts/dependency-injection/#argument-substitution).

Also thrown by `ObjectFactoryInterface::make()` for the same problems in the values you pass: an unknown parameter, a value of the wrong type, a value for a class without a constructor, a scalar or array for a union-typed parameter, or a class bound to a closure. See [Building Objects with Runtime Values](/docs/concepts/dependency-injection/#building-objects-with-runtime-values).

Implements `Psr\Container\ContainerExceptionInterface`.

### ArgumentConflictException

```php
use Marko\Core\Exceptions\ArgumentConflictException;
```

Thrown when two modules of the same priority set the same constructor parameter of the same class, the same way `BindingConflictException` protects bindings. Resolve it by setting that parameter from a higher-priority module, such as your app module, or by removing the duplicate entry.

### BindingConflictException

```php
use Marko\Core\Exceptions\BindingConflictException;
```

Thrown at boot in two cases, and both messages name the modules:

- **Two modules of the same priority bind one interface** (`multipleBindings()`). Bind the interface in a module of higher priority (`app/` overrides `modules/` overrides `vendor/`), or remove the duplicate. If one binding is only a backup, move it to `fallbacks`.
- **Two modules of the same priority declare a fallback for one interface, and no module binds it** (`multipleFallbacks()`). Bind the interface under `bindings` in an app module. A binding, or a fallback of a higher priority, outranks the fallbacks, and then nothing is thrown.

### BindingException

```php
use Marko\Core\Exceptions\BindingException;
```

Thrown by the container when it can't build what you asked for: an interface with no binding, a constructor parameter it can't autowire, or a type that doesn't exist at all. The last case usually means an optional package isn't installed. For example, resolving a class whose constructor takes `Marko\Cache\Contracts\CacheInterface` without `marko/cache` installed throws `Cannot resolve 'Marko\Cache\Contracts\CacheInterface': no class or interface with that name exists`, naming the class that needed it and suggesting `composer require marko/cache`. You never get a bare `ReflectionException`. An enum with no default that nothing provides throws `BindingException::enumCannotBeBuilt()`, because an enum cannot be instantiated. With a default, the parameter takes it.

Implements `Psr\Container\ContainerExceptionInterface`.

### CircularDependencyException

```php
use Marko\Core\Exceptions\CircularDependencyException;
```

Thrown by the container when a mutual constructor dependency cycle is detected (e.g. class A requires class B which requires class A). Rather than exhausting the call stack, the container detects the cycle and throws immediately with a human-readable chain (`A -> B -> A`) and a suggestion to remove the circular reference.

Implements `Psr\Container\ContainerExceptionInterface`.

### DiscoveryCacheException

```php
use Marko\Core\Exceptions\DiscoveryCacheException;
```

Thrown by `Application::initialize()` when the discovery cache file is corrupt, structurally invalid, stale, or carries a version number that does not match the running core version, and by `discovery:cache` when a contributor is invalid. There is no silent fallback --- a bad cache is a loud error.

Named constructors:

| Method | When thrown |
|---|---|
| `DiscoveryCacheException::invalidEnabledValue($value)` | `DISCOVERY_CACHE_ENABLED` holds something other than an accepted boolean |
| `DiscoveryCacheException::untrusted($path, $reason)` | The cache file or its directory is world-writable or owned by another user (see [Cache file security](#cache-file-security)) |
| `DiscoveryCacheException::unreadable($path)` | Cache file exists but cannot be read |
| `DiscoveryCacheException::malformed($path, $reason)` | Cache file structure is invalid or missing required keys |
| `DiscoveryCacheException::versionMismatch($path, $found, $expected)` | Cache was compiled by a different core version |
| `DiscoveryCacheException::stale($path, $reason)` | Installed packages, module directories, root `config/*.php` files or a module's `module.php` changed since the cache was compiled |
| `DiscoveryCacheException::missingSection($path, $key)` | A cached boot asked for a contributor section the cache does not hold |
| `DiscoveryCacheException::malformedSection($key, $reason)` | A contributor section has the wrong shape when hydrated |
| `DiscoveryCacheException::invalidContributor($module, $class, $reason)` | A `discovery` entry in `module.php` is not an existing `DiscoveryCacheContributorInterface` (thrown by `discovery:cache`) |
| `DiscoveryCacheException::duplicateContributorKey($key, $first, $second)` | Two contributors use the same `key()` (thrown by `discovery:cache`) |
| `DiscoveryCacheException::unexportableSection($key, $class, $reason)` | A contributor returned objects or closures (thrown by `discovery:cache`) |
| `DiscoveryCacheException::notWritable($path, $reason)` | Cache directory or file is not writable (thrown by `discovery:cache` and `discovery:clear`); the context carries the operating system's reason, such as `Permission denied` |

Fix for a bad cache file: `marko discovery:cache` (or `marko discovery:clear` to fall back to live discovery). Both commands boot without the cache, so they work while it is broken.

### EnvironmentException

```php
use Marko\Core\Exceptions\EnvironmentException;
```

Thrown by [`EnvironmentVariables`](#environmentvariables): `EnvironmentException::alreadyRecording()` when `startRecording()` is called during a recording, and `EnvironmentException::notRecording()` when `stopRecording()` is called without one.

### PreferenceConflictException

```php
use Marko\Core\Exceptions\PreferenceConflictException;
```

Thrown at discovery in three cases:

- **Two modules of the same priority prefer the same class** (`multiplePreferences()`). Move one Preference to a module of higher priority, or remove the duplicate.
- **A `#[Preference]` replaces an interface** (`replacesInterface()`). Interfaces are bound, not replaced. The message shows the `bindings` line to put in `module.php`. Remove the attribute and add the line. `marko discovery:cache` fails with the same error.
- **A chain of Preferences is a cycle** (`circularPreference()`). Remove the cycle.

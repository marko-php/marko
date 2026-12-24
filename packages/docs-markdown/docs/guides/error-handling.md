---
title: Error Handling
description: Marko's "loud errors" philosophy — every error helps you fix it.
---

Marko follows a **loud errors** philosophy. No silent failures. Every error includes three things:

1. **What went wrong** — a clear description
2. **Context** — the relevant data and state
3. **Suggestion** — how to fix it

## MarkoException

Most framework exceptions extend `MarkoException`, which carries a context and a suggestion alongside the message:

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

class MarkoException extends \Exception
{
    public function __construct(
        string $message,
        private readonly string $context = '',
        private readonly string $suggestion = '',
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getContext(): string
    {
        return $this->context;
    }

    public function getSuggestion(): string
    {
        return $this->suggestion;
    }
}
```

`MarkoException` implements `DetailedExceptionInterface`. An exception that has to extend another class can implement the interface (`getContext()` and `getSuggestion()`) instead, and the error page, error reports and logs show both texts. See [marko/core](/docs/packages/core/#detailedexceptioninterface).

## Throwing Helpful Errors

When creating exceptions in your modules, always include context and a suggestion:

```php
use Marko\Core\Exceptions\MarkoException;

throw new MarkoException(
    message: "Module 'acme/payments' could not be loaded",
    context: "Module 'acme/payments' at /app/modules/acme/payments — composer.json missing \"extra.marko.module\" key",
    suggestion: 'Add {"extra": {"marko": {"module": true}}} to the module\'s composer.json',
);
```

## Error Display

Marko provides two error display packages:

| Package | Best For |
|---|---|
| `marko/errors-simple` | Production — minimal, safe output |
| `marko/errors-advanced` | Development — full stack trace, context, suggestions |

`marko/errors-simple` comes with `marko/framework`. To use the advanced handler, install it:

```bash
composer require marko/errors-advanced
```

Installing the package is enough. It binds the error handler, which replaces the [fallback](/docs/concepts/dependency-injection/#fallbacks) that `marko/errors-simple` declares.

On the command line, a script that ends with an uncaught exception exits with status 255, so cron jobs, deploy scripts and CI see a failed script. The `marko` command returns 1 for a failed command.

## Logging Unexpected Exceptions

An unexpected exception is one that is not an HTTP exception such as a `404`. With [`marko/log`](/docs/packages/log/) installed, every unexpected exception that nothing handles during a request is written to your log, once, with the request method, path and route. A new project from `marko/skeleton` logs them to `storage/logs` without any setup.

Turn it off per environment:

```bash title=".env"
LOG_UNHANDLED_EXCEPTIONS=false
```

A middleware of your own that catches an exception, logs it and returns a response has handled it, so it is logged once, by you. A middleware that logs an exception and throws it again makes a second record: Marko cannot know that you logged it. Remove the logging there, tell Marko with [`LoggedExceptions::add()`](/docs/packages/core/#loggedexceptions), or turn the setting off.

Exceptions before routing, while a streamed response is sent, in console commands and in queue jobs are not covered. See [Unexpected Exceptions](/docs/packages/log/#unexpected-exceptions) for the details.

## Reporting Unexpected Exceptions

The same exceptions can also go to a service such as Sentry. Add a class that implements `ErrorReporterInterface` to `error_reporters` in `config/routing.php`, under a name of your choice. It gets an `ErrorReport` that also holds the request method, path and route. It needs `marko/errors`, which `marko/framework` and `marko/log` install.

An app can also render its own page for these exceptions. See [Reporting and rendering unexpected exceptions](/docs/packages/routing/#reporting-and-rendering-unexpected-exceptions) for the setup and for what is not covered.

## Deprecations

Both error display packages write each distinct deprecation your app triggers to `storage/deprecations.log`, in every environment. Read it before an upgrade. See [Deprecation Log](/docs/packages/errors-simple/#deprecation-log) for what is recorded, what is not, and how to replace the log.

## What Makes Errors "Loud"

A loud error is one that:

- **Never returns null when it should throw** — if something is wrong, you hear about it immediately
- **Fails at boot time, not request time** — route conflicts, binding conflicts, and invalid constructor arguments are caught when the app starts
- **Includes enough context to debug without a stack trace** — the error message alone should tell you what to fix

## Next Steps

- [Testing](/docs/guides/testing/) — test error scenarios
- [Configuration](/docs/getting-started/configuration/) — configure error display
- [Errors package reference](/docs/packages/errors/) — full API details

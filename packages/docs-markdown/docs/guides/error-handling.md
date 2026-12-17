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

## Reporting Unexpected Exceptions

An exception that is not an HTTP exception, thrown while a request is handled, can be sent to a service such as Sentry. List a class that implements `ErrorReporterInterface` under `error_reporters` in `config/routing.php`. It gets an `ErrorReport` that also holds the request method, path and route. The list is empty by default and needs `marko/errors`.

An app can also render its own page for these exceptions. See [Reporting and rendering unexpected exceptions](/docs/packages/routing/#reporting-and-rendering-unexpected-exceptions) for the setup and for what is not covered.

## What Makes Errors "Loud"

A loud error is one that:

- **Never returns null when it should throw** — if something is wrong, you hear about it immediately
- **Fails at boot time, not request time** — route conflicts, binding conflicts, and invalid constructor arguments are caught when the app starts
- **Includes enough context to debug without a stack trace** — the error message alone should tell you what to fix

## Next Steps

- [Testing](/docs/guides/testing/) — test error scenarios
- [Configuration](/docs/getting-started/configuration/) — configure error display
- [Errors package reference](/docs/packages/errors/) — full API details

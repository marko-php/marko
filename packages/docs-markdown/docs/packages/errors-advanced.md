---
title: marko/errors-advanced
description: Pretty error pages with syntax-highlighted code, stack traces, and request details for fast debugging during development.
---

Pretty error pages with syntax-highlighted code, stack traces, and request details --- so you can diagnose issues at a glance during development. Errors Advanced implements `ErrorHandlerInterface` with a rich HTML error page that displays the error message, syntax-highlighted source code around the error line, full stack trace with code context, request data (headers, query, POST), and environment info. In production, it shows a safe generic error page and sends status `500`; API clients that accept JSON get a JSON body instead. Sensitive data (passwords, tokens, API keys) is automatically masked in request output. CLI errors fall back to plain text.

Non-fatal PHP errors (warnings, notices, deprecations) never replace the response: the web SAPI reports them via `error_log`, and the CLI writes them to `STDERR`. Only fatal errors and uncaught exceptions render the error page, as in errors-simple.

This handler also records deprecations in `storage/deprecations.log`, the same way as errors-simple. See [Deprecation Log](/docs/packages/errors-simple/#deprecation-log) for what is recorded and how to replace the log.

The one exception is a warning in a development web request (`MARKO_ENV` of `development`, `dev` or `local`). It is thrown as an `ErrorException`, so the request stops at the line that warned and the error page shows it. Code that runs on after a warning in production (a failed `imagecreatefromstring()` that returns `false`, for example) shows the error page in development instead, so check its input before the call rather than relying on the warning.

## Installation

```bash
composer require marko/errors-advanced
```

This gives you a more detailed error display than the default `marko/errors-simple` handler. This package binds `ErrorHandlerInterface` to `AdvancedErrorHandler`, which replaces the fallback that `marko/errors-simple` declares. `marko/errors-simple`, which it requires, registers the handler at boot. It unregisters the handler when [`Application::shutdown()`](/docs/packages/core/#shutting-down) runs. No configuration is needed.

## Usage

### For Module Developers

You do not need to do anything special --- just throw exceptions. The advanced error handler is registered automatically and catches all uncaught exceptions:

```php
use Marko\Core\Exceptions\MarkoException;

throw new MarkoException(
    message: 'Order processing failed',
    context: 'Processing order #12345',
    suggestion: 'Check the payment gateway configuration in config/payments.php',
);
```

The error page will display:

- The exception message
- The file and line number
- Syntax-highlighted code around the error
- Full stack trace with expandable code snippets
- Request headers, query params, and POST data
- PHP version and server info

### Environment-Aware Display

- **Development** --- Full error details with source code and stack traces
- **Production** --- Generic "An error occurred" page with no file paths, source code, trace, or request data
- **CLI** --- Plain text output via the text formatter. A script that ends with an uncaught exception exits with status 255.

Detection uses core's [`AppEnvironment`](/docs/packages/core/#application-environment), exactly like [marko/errors-simple](/docs/packages/errors-simple/#setting-environment-mode): `MARKO_ENV` (falling back to `APP_ENV`) set to `development`, `dev` or `local` shows full details; any other value --- `production`, `staging`, or no value at all --- renders the generic page. This package binds `ErrorHandlerInterface` to `AdvancedErrorHandler`. The container autowires its errors-simple `Environment` with the shared `AppEnvironment`, and the handler builds its `PrettyHtmlFormatter` from the same `AppEnvironment`, so both error handlers always agree.

### Status Codes and JSON

In the web SAPI the handler clears any half-rendered output buffers, then sends status `500` --- or, for an `HttpExceptionInterface` thrown outside the routing pipeline, that exception's status and headers. When the request wants JSON (see [JSON or HTML](/docs/packages/routing/#json-or-html)), it responds with `Content-Type: application/json`: `{"message": "Server Error"}` in production, or the message, exception class, location and a trace trimmed to 20 frames in development. An HTTP exception whose `getResponseData()` cannot be [written as JSON](/docs/packages/core/#objects-that-cannot-be-written) is answered with its own status and headers and only `message`; the reason goes to PHP's error log. This matches [marko/errors-simple](/docs/packages/errors-simple/#status-codes-and-json).

Client errors such as `404`, `419` and `422` are rendered by the routing pipeline and never reach this handler --- see [Errors and HTTP Exceptions](/docs/packages/routing/#errors-and-http-exceptions). Other exceptions that nothing in the pipeline handles are first reported to the `routing.error_reporters` (with [`marko/log`](/docs/packages/log/#unexpected-exceptions) installed, they are logged), and an app can render its own page for them; otherwise they reach this handler (see [Reporting and rendering unexpected exceptions](/docs/packages/routing/#reporting-and-rendering-unexpected-exceptions)).

### Sensitive Data Masking

Request data displayed in error pages is automatically masked for fields and headers whose names contain:

- `password`, `api_key`, `apikey`, `token`, `secret`, `session`, `csrf`, `auth`, `key`

The following headers are always masked as well:

- `Authorization`, `Proxy-Authorization`, `Cookie`, `X-Api-Key`, `X-Auth-Token`, `X-Csrf-Token`, `X-Xsrf-Token`

These appear as `********` in the error output. Masking is handled by `RequestDataCollector`, which normalizes names (stripping underscores and dashes, lowercasing) before matching --- so variations like `api_key`, `apiKey`, `ApiKey`, and `X-Api-Key` are all caught. Nested values (such as `?filter[status]=active`) are rendered as JSON, and list-style input with integer keys (`?ids[]=1`) is handled.

## Customization

`AdvancedErrorHandler` builds its formatters itself, so customize the page by passing your own formatter. This package only sets the `prettyHtmlFormatter` argument of `AdvancedErrorHandler` to `null`; every other constructor parameter autowires. Override just that argument in your app module (app arguments take priority over vendor ones):

```php title="app/web/module.php"
<?php

declare(strict_types=1);

use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use App\Web\Errors\CustomHtmlFormatter;

return [
    'arguments' => [
        AdvancedErrorHandler::class => [
            'prettyHtmlFormatter' => CustomHtmlFormatter::class,
        ],
    ],
];
```

The class name is resolved through the container, so `CustomHtmlFormatter` can take the `AppEnvironment` in its constructor and have it autowired. See [Argument Substitution](/docs/concepts/dependency-injection/#argument-substitution).

A `PrettyHtmlFormatter` subclass takes the same `AppEnvironment`. When none is passed it builds one that reads the real `MARKO_ENV`/`APP_ENV`, so an unconfigured formatter fails safe to the generic page.

## API Reference

### AdvancedErrorHandler

The main error handler. Implements `ErrorHandlerInterface` from [marko/errors](/docs/packages/errors/) and delegates to the appropriate formatter based on environment. It stamps each `ErrorReport` it builds with the time from the injected PSR-20 `ClockInterface` ([`marko/clock`](/docs/packages/clock/)), so a [`FakeClock`](/docs/packages/testing/#fakeclock) freezes report timestamps in tests.

```php
<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced;

use Marko\Errors\Contracts\DeprecationLogInterface;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;
use Marko\ErrorsSimple\Environment;
use Psr\Clock\ClockInterface;
use Throwable;

class AdvancedErrorHandler implements ErrorHandlerInterface
{
    public function __construct(
        ClockInterface $clock, // stamps each ErrorReport
        DeprecationLogInterface $deprecationLog, // records each deprecation
        ?Environment $environment = null,
        ?FormatterInterface $prettyHtmlFormatter = null, // defaults to an environment-aware PrettyHtmlFormatter
    );

    public function handle(ErrorReport $report): void;
    public function handleException(Throwable $exception): void;
    public function handleError(
        int $level,
        string $message,
        string $file,
        int $line,
    ): bool;
    public function register(): void;
    public function unregister(): void;
}
```

### PrettyHtmlFormatter

Renders the rich HTML error page in development and a safe generic page in production. Implements `FormatterInterface` from [marko/errors](/docs/packages/errors/).

```php
<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced;

use Marko\Core\Environment\AppEnvironment;
use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;

class PrettyHtmlFormatter implements FormatterInterface
{
    public function __construct(
        ?SyntaxHighlighter $highlighter = null,
        AppEnvironment $environment = new AppEnvironment(), // details only for development, dev or local
        ?RequestDataCollector $requestCollector = null,
        int $contextLines = 3,
    );

    public function format(ErrorReport $report): string;
}
```

### SyntaxHighlighter

Tokenizes PHP source code and wraps tokens in styled `<span>` elements. Supports light and dark mode via `prefers-color-scheme`.

```php
<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced;

class SyntaxHighlighter
{
    public function getCss(): string;
    public function highlight(string $code): string;
    public function highlightWithContext(
        string $code,
        int $errorLine,
        int $contextLines = 3,
    ): string;
}
```

### RequestDataCollector

Collects request data (method, URI, headers, query, POST, cookies, server info) and masks sensitive fields before display.

```php
<?php

declare(strict_types=1);

namespace Marko\ErrorsAdvanced;

class RequestDataCollector
{
    public function collect(): array;
}
```

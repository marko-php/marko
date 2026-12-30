---
title: marko/errors
description: Interfaces for error handling — defines how errors are captured and structured, not how they're displayed.
---

Interfaces for error handling --- defines how errors are captured and structured, not how they're displayed. This package provides the contracts (`ErrorHandlerInterface`, `ErrorReporterInterface`, `FormatterInterface`, `DeprecationLogInterface`) and data structures (`ErrorReport`, `Severity`) that error handlers implement. It standardizes how errors are captured: not just the exception, but the context of what was happening and suggestions for how to fix it.

**This package has no implementation.** Install `marko/errors-simple` (or another driver) for actual error handling.

## Installation

```bash
composer require marko/errors
```

Note: You typically install an implementation package (like `marko/errors-simple`) which requires this automatically.

## Usage

### In Your Modules

When building modules in `app/` or `modules/`, you don't need to interact with error handling directly --- it works automatically. Just throw exceptions:

```php
use Marko\Core\Exceptions\MarkoException;

// Your module code - just throw exceptions normally
throw new \RuntimeException('Something went wrong');

// Or use MarkoException for richer context
throw new MarkoException(
    message: 'User not found',
    context: 'Loading user profile for dashboard',
    suggestion: 'Verify the user ID exists in the database',
);
```

An exception that has to extend another class can implement `Marko\Core\Exceptions\DetailedExceptionInterface` (`getContext()` and `getSuggestion()`) to carry the same texts.

The registered error handler catches and formats these automatically.

### Type-Hinting the Handler

If you need to interact with the error handler directly:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Throwable;

class MyService
{
    public function __construct(
        private ErrorHandlerInterface $errorHandler,
    ) {}

    public function doSomething(): void
    {
        // Manually handle an exception if needed
        try {
            $this->riskyOperation();
        } catch (Throwable $e) {
            $this->errorHandler->handleException($e);
        }
    }
}
```

### Creating Error Reports

The report does not read the system time itself. Pass the instant it happened, read from the PSR-20 `ClockInterface` that [`marko/clock`](/docs/packages/clock/) binds, so tests can freeze it with [`FakeClock`](/docs/packages/testing/#fakeclock):

```php
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;
use Psr\Clock\ClockInterface;

// $clock is an injected ClockInterface
$report = ErrorReport::fromThrowable($exception, Severity::Error, $clock->now());
```

## Creating Custom Implementations

### Custom Error Handler

Implement `ErrorHandlerInterface` and bind it in your module's `module.php`:

```php title="app/my-app/module.php"
<?php

declare(strict_types=1);

use App\Web\Errors\MyErrorHandler;
use Marko\Errors\Contracts\ErrorHandlerInterface;

return [
    'bindings' => [
        ErrorHandlerInterface::class => MyErrorHandler::class,
    ],
];
```

```php title="app/web/src/Errors/MyErrorHandler.php"
<?php

declare(strict_types=1);

namespace App\Web\Errors;

use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\Errors\ErrorReport;

class MyErrorHandler implements ErrorHandlerInterface
{
    public function handle(
        ErrorReport $report,
    ): void {
        // Your handling logic
    }

    // ... implement other methods
}
```

### Custom Error Reporter

For external services (Sentry, Bugsnag, etc.):

```php title="app/web/src/Errors/SentryReporter.php"
<?php

declare(strict_types=1);

namespace App\Web\Errors;

use Marko\Errors\Contracts\ErrorReporterInterface;
use Marko\Errors\ErrorReport;
use Marko\Errors\Severity;

class SentryReporter implements ErrorReporterInterface
{
    public function shouldReport(
        ErrorReport $report,
    ): bool {
        return $report->severity === Severity::Error;
    }

    public function report(
        ErrorReport $report,
    ): void {
        \Sentry\captureException($report->throwable);
    }
}
```

Register the reporter in `config/routing.php` under a name of your choice, so [marko/routing](/docs/packages/routing/) calls it for every unexpected exception that nothing handled during a request:

```php title="config/routing.php"
<?php

declare(strict_types=1);

use App\Web\Errors\SentryReporter;

return [
    'error_reporters' => [
        'sentry' => SentryReporter::class,
    ],
];
```

[`marko/log`](/docs/packages/log/#unexpected-exceptions) ships a reporter that writes these exceptions to your log, and adds it by itself.

The reporter gets an `ErrorReport` with `$report->request` set to a `RequestContext`: the request method, the path without its query string, and the route as `Controller::action` (or `null` when no route matched). The path can hold a secret, such as `/reset/{token}`, so check it before you send it to another service. See [Reporting and rendering unexpected exceptions](/docs/packages/routing/#reporting-and-rendering-unexpected-exceptions) for what is and is not covered.

### Custom Formatter

Format error reports for different output targets (text, HTML, JSON, etc.):

```php title="app/web/src/Errors/JsonFormatter.php"
<?php

declare(strict_types=1);

namespace App\Web\Errors;

use Marko\Errors\Contracts\FormatterInterface;
use Marko\Errors\ErrorReport;

class JsonFormatter implements FormatterInterface
{
    public function format(
        ErrorReport $report,
    ): string {
        return json_encode([
            'id' => $report->id,
            'message' => $report->message,
            'severity' => $report->severity->label(),
            'file' => $report->file,
            'line' => $report->line,
        ]);
    }
}
```

## API Reference

### ErrorHandlerInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Errors\Contracts;

use Marko\Errors\ErrorReport;
use Throwable;

interface ErrorHandlerInterface
{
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

### ErrorReporterInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Errors\Contracts;

use Marko\Errors\ErrorReport;

interface ErrorReporterInterface
{
    public function report(ErrorReport $report): void;
    public function shouldReport(ErrorReport $report): bool;
}
```

### FormatterInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Errors\Contracts;

use Marko\Errors\ErrorReport;

interface FormatterInterface
{
    public function format(ErrorReport $report): string;
}
```

### DeprecationLogInterface

Records a deprecation, so it is noticed before the release that removes it. [marko/errors-simple](/docs/packages/errors-simple/#deprecation-log) provides the default, which writes to `storage/deprecations.log`, and shows how to replace it.

```php
<?php

declare(strict_types=1);

namespace Marko\Errors\Contracts;

use Marko\Errors\ErrorReport;

interface DeprecationLogInterface
{
    public function record(ErrorReport $report): void;
}
```

An implementation must follow these rules:

- `record()` runs inside PHP's error handler, so it must not throw.
- It must not depend on `ErrorHandlerInterface`. The handlers depend on the log, so that is a circular dependency.
- It must not depend on anything that a module's boot callback sets up. The log is built in the boot callback of `marko/errors-simple`, before most modules boot.

The shipped handlers record deprecations in their `handleError()`. A handler of your own that replaces them must call `record()` itself, or only the deprecations raised during boot are recorded.

### ErrorReport

```php
<?php

declare(strict_types=1);

namespace Marko\Errors;

use DateTimeImmutable;
use Throwable;

readonly class ErrorReport
{
    public string $id;
    public string $message;
    public int|string $code;
    public Throwable $throwable;
    public array $trace;
    public string $file;
    public int $line;
    public Severity $severity;
    public DateTimeImmutable $timestamp;
    public string $context;      // From a DetailedExceptionInterface exception, such as MarkoException
    public string $suggestion;   // From a DetailedExceptionInterface exception, such as MarkoException
    public ?Throwable $previous;
    public ?RequestContext $request; // null outside the middleware pipeline

    public static function fromThrowable(
        Throwable $throwable,
        Severity $severity,
        DateTimeImmutable $timestamp,
        ?RequestContext $request = null,
    ): self;
}
```

### RequestContext

The request that was running when the error happened. It has no query string, headers or body, because they can hold tokens and passwords.

```php
<?php

declare(strict_types=1);

namespace Marko\Errors;

readonly class RequestContext
{
    public function __construct(
        public string $method,
        public string $path,           // without the query string
        public ?string $route = null,  // Controller::action, or null
    ) {}
}
```

### Severity

```php
<?php

declare(strict_types=1);

namespace Marko\Errors;

enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Notice = 'notice';
    case Deprecated = 'deprecated';

    public static function fromErrorLevel(int $level): self;
    public function label(): string;
    public function color(): string;  // ANSI color code
}
```

## Related Packages

- [marko/errors-simple](/docs/packages/errors-simple/) --- The default error handler
- [marko/errors-advanced](/docs/packages/errors-advanced/) --- Rich error pages for development
- [marko/core](/docs/packages/core/) --- Provides `MarkoException` and `DetailedExceptionInterface`, which carry the `context` and `suggestion` fields

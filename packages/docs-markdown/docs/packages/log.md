---
title: marko/log
description: Logging contracts, the shared logger and formatters -- define how your application logs messages without coupling to a storage backend.
---

Logging contracts, the shared logger and formatters --- define how your application logs messages without coupling to a storage backend. This package provides `LoggerInterface` and the `Logger` it is bound to, the `LogHandlerInterface` that handler packages implement, log levels as a backed enum, the `LogRecord` value object, `LineFormatter` and `JsonFormatter`, and typed `LogConfig` for accessing log settings. The `Logger` applies the level threshold, builds each record and passes it to every configured handler. It writes nothing itself: install a handler package such as [`marko/log-file`](/docs/packages/log-file/) or [`marko/log-stream`](/docs/packages/log-stream/).

## Installation

```bash
composer require marko/log
```

Note: You also need a handler package such as `marko/log-file` or `marko/log-stream`. Without one, resolving `LoggerInterface` throws `NoDriverException`, which lists the packages to install.

## Configuration

```php title="config/log.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'handlers' => Env::list('LOG_HANDLERS', ['file']),
    'formatter' => Env::string('LOG_FORMATTER', 'line'),
    'path' => Env::string('LOG_PATH', 'storage/logs'),
    'level' => Env::string('LOG_LEVEL', 'debug'),
    'channel' => Env::string('LOG_CHANNEL', 'app'),
    'unhandled_exceptions' => Env::bool('LOG_UNHANDLED_EXCEPTIONS', true),
    'format' => '[{datetime}] {channel}.{level}: {message} {context}',
    'date_format' => 'Y-m-d H:i:s',
    'max_files' => Env::int('LOG_MAX_FILES', 30, Range::atLeast(0)), // days, 0 keeps files forever
    'max_file_size' => Env::int('LOG_MAX_FILE_SIZE', 10 * 1024 * 1024, Range::atLeast(1)),
    'escape_newlines' => true,
    'redact_keys' => [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'cookie',
    ],
    'file_mode' => 0600,
    'dir_mode' => 0700,
];
```

| Key | Env | Default | Description |
|---|---|---|---|
| `handlers` | `LOG_HANDLERS` | `file` | Handlers that receive every record, in order. A comma-separated list stacks them: `file,stream` |
| `formatter` | `LOG_FORMATTER` | `line` | `line` (the `format` below) or `json` (one JSON object per line) |
| `level` | `LOG_LEVEL` | `debug` | Minimum severity --- messages below this are skipped |
| `channel` | `LOG_CHANNEL` | `app` | Channel name in each record (and in log file names) |
| `format`, `date_format`, `escape_newlines` | --- | see above | `LineFormatter` settings |
| `unhandled_exceptions` | `LOG_UNHANDLED_EXCEPTIONS` | `true` | Log every [unexpected exception](#unexpected-exceptions) that nothing handles during a request |
| `redact_keys` | --- | see above | Context keys masked by both formatters |
| `path`, `max_files`, `max_file_size`, `file_mode`, `dir_mode` | `LOG_PATH`, ... | see above | File settings, read by [`marko/log-file`](/docs/packages/log-file/) and `log:clear`. A relative `path` resolves against the project root, an absolute one is used as is. A `path` inside the project's `public/` directory is refused with `InsecureLogPathException`, because the web server would serve the log files. `max_files` is the number of days to keep log files: `marko/log-file` deletes older ones [by itself](/docs/packages/log-file/#automatic-cleanup), and `0` keeps them forever. A negative number throws `InvalidLogConfigException` |

> **Upgrade note:** a relative `log.path` used to be resolved against the process working directory, which under PHP-FPM, CGI or mod_php is `public/`. Deployments that logged to `public/storage/logs` there now log to `<project>/storage/logs`. Delete the old `public/storage/logs` directory, since the web server could serve it.

> **Upgrade note:** a `log.path` that resolves to `public/` or inside it now throws `InsecureLogPathException`, naming the resolved path and the public directory. The error fires when the logger is first created (the first log write, or `log:clear`), not at boot. Move the logs outside `public/`, for example `LOG_PATH=storage/logs`, and delete the old directory under `public/`. The check is textual: a symlink from `storage/` into `public/` is not detected, and only a docroot named `public/` is protected. Windows backslash paths are not detected.

### Handlers

Each handler package adds its name to `log.handler_map` through its own `config/log.php`, merged with this one. Installing a package makes its name available; `log.handlers` picks which run:

| Name | Package | Writes to |
|---|---|---|
| `file` | [`marko/log-file`](/docs/packages/log-file/) | Rotated files in `log.path` |
| `stream` | [`marko/log-stream`](/docs/packages/log-stream/) | `php://stderr` or `php://stdout` |

Handler packages don't bind `LoggerInterface`, so several can be installed together and switched per environment:

```bash
# Development: files, plus the terminal
LOG_HANDLERS=file,stream

# Production container: stderr only, as JSON for the log collector
LOG_HANDLERS=stream
LOG_FORMATTER=json
```

An unknown or uninstalled name in `log.handlers` throws `InvalidLogConfigException`, listing the installed handlers. So does an empty list, or a name listed twice. Nothing is silently dropped.

## Usage

### Logging Messages

Inject the logger interface and call level-specific methods:

```php title="app/shop/src/Service/OrderService.php"
<?php

declare(strict_types=1);

namespace App\Shop\Service;

use Marko\Log\Contracts\LoggerInterface;

class OrderService
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function placeOrder(
        int $orderId,
    ): void {
        $this->logger->info('Order placed', ['order_id' => $orderId]);

        // On failure:
        $this->logger->error('Payment failed for order {order_id}', [
            'order_id' => $orderId,
        ]);
    }
}
```

Context placeholders (`{key}`) are interpolated automatically from the context array.

### Log Levels

Eight severity levels via the `LogLevel` enum (most to least severe):

- `Emergency` --- System unusable
- `Alert` --- Immediate action required
- `Critical` --- Critical conditions
- `Error` --- Runtime errors
- `Warning` --- Exceptional but non-error conditions
- `Notice` --- Normal but significant events
- `Info` --- Interesting events
- `Debug` --- Detailed debug information

Each level has a numeric severity (lower numbers are more severe). Use `meetsThreshold()` to check whether a level is severe enough:

```php
use Marko\Log\LogLevel;

LogLevel::Error->meetsThreshold(LogLevel::Warning); // true (Error is more severe)
LogLevel::Debug->meetsThreshold(LogLevel::Warning); // false
```

### Using a Specific Level

```php
use Marko\Log\LogLevel;

$this->logger->log(LogLevel::Warning, 'Disk space low', [
    'free_mb' => 120,
]);
```

### Reading Configuration

The `LogConfig` class provides typed access to log configuration values:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Log\Config\LogConfig;

class MyService
{
    public function __construct(
        private LogConfig $logConfig,
    ) {}

    public function setup(): void
    {
        $handlers = $this->logConfig->handlers(); // ['file' => FileLogHandler::class, ...]
        $formatter = $this->logConfig->formatter(); // 'line' or 'json'
        $path = $this->logConfig->path();
        $level = $this->logConfig->level();
        $channel = $this->logConfig->channel();
        $format = $this->logConfig->format();
        $dateFormat = $this->logConfig->dateFormat();
        $maxFiles = $this->logConfig->maxFiles();
        $maxFileSize = $this->logConfig->maxFileSize();
        $escapeNewlines = $this->logConfig->escapeNewlines(); // default true
        $redactKeys = $this->logConfig->redactKeys(); // password, token, secret, ...
        $fileMode = $this->logConfig->fileMode(); // default 0600
        $dirMode = $this->logConfig->dirMode(); // default 0700
    }
}
```

### Unexpected Exceptions

An exception that nothing handles during a request is logged for you, once, as an error. It must be unexpected: HTTP exceptions such as a `404` or a failed validation are normal answers and are not logged. The record holds the exception with its trace and previous exceptions, and the request method, path and route, with the usual [redaction](#configuration):

```
[2026-01-21 09:30:15] app.ERROR: RuntimeException: Payment gateway is down {"exception":{...},"request":{"method":"POST","path":"/checkout","route":"App\\Shop\\CheckoutController::pay"}}
```

There is nothing to set up. To turn it off, per environment if you like:

```bash title=".env"
LOG_UNHANDLED_EXCEPTIONS=false
```

Other [error reporters](/docs/packages/routing/#reporting-and-rendering-unexpected-exceptions) keep running. With a [discovery cache](/docs/packages/core/#deploying-to-production), run `marko discovery:cache` again after you change the setting.

When it is logged by you and not by Marko:

- A middleware that catches the exception and returns a response has handled it. Marko logs nothing, so your own log line is the only one.
- A middleware that logs the exception and throws it again makes a second record, because Marko cannot know that you logged it. Remove the logging there, tell Marko with [`LoggedExceptions::add()`](/docs/packages/core/#loggedexceptions), or turn the setting off.

Not logged by this:

- Exceptions before routing, while a streamed response is sent, in console commands and in queue jobs.
- Every exception when `LOG_LEVEL` is above `error`.
- Every exception when the app or a package binds its own `UnhandledExceptionHandlerInterface` that does not extend `UnhandledExceptionHandler`.

The path can hold a secret, such as `/reset/{token}`. The query string, headers and body are never logged.

If the log itself fails, for example because no handler package is installed, the exception goes to PHP's error log instead. Without an error handler package such as [`marko/errors-simple`](/docs/packages/errors-simple/), PHP also writes an uncaught exception to its own log. `marko/framework` installs one.

The reporter is `Marko\Log\Error\LogErrorReporter`, named `log` in `routing.error_reporters`. [`marko/routing`](/docs/packages/routing/) calls it.

### CLI Commands

| Command | Description |
|---------|-------------|
| `marko log:clear` | Clear log files older than configured `max_files` days |
| `marko log:clear --days=7` | Clear log files older than 7 days |

You rarely need `log:clear`: `marko/log-file` [cleans up](/docs/packages/log-file/#automatic-cleanup) each time it starts a new file. The command is for what that leaves behind, such as the files of a channel that no longer logs. It looks at every `*.log` file in `log.path`, whatever its channel. With `max_files` set to `0` it deletes nothing unless you pass `--days`. A file it cannot delete is named with the reason, and the command then exits with `1`.

`log:clear` measures file age against the PSR-20 `ClockInterface` bound by [`marko/clock`](/docs/packages/clock/), so the cutoff is "now" on the same clock the rest of the application uses (a [`FakeClock`](/docs/packages/testing/#fakeclock) in tests).

## Customization

### JSON Output

Set `LOG_FORMATTER=json` to write each record as one JSON object per line, for log collectors:

```
{"datetime":"2026-01-21T10:30:45.000+00:00","level":"error","channel":"app","message":"Payment failed for order 42","context":{"order_id":42}}
```

`JsonFormatter` normalizes the context (see [Context Normalization](#context-normalization)) and applies the same `redact_keys` as `LineFormatter`, so every context value is encodable instead of failing. Invalid UTF-8 is replaced with U+FFFD in the affected value rather than turning the whole context into `{}`, `INF`/`NAN` become strings and resources become their type. JSON escapes newlines, control characters and U+2028/U+2029, so a record is always one line.

### Context Normalization

Every built-in formatter (`LineFormatter` and `JsonFormatter`) turns the context into plain arrays and scalars before redaction, so redaction sees every value that is written:

- **Objects** become their public properties, which are redacted by key name like any array. An object without public properties becomes its class name, and a `Stringable` object becomes its `__toString()` value.
- **Hidden properties** --- a property marked [`#[Hidden]`](/docs/packages/core/#hidden-properties) is left out of the context. An entity is logged by its public properties, or as its string when it is `Stringable` and has no hidden property. When nothing is visible, the class name is written. `print_r()`, `var_dump()` and the debugbar for objects that are not entities do not leave hidden properties out.
- **Depth and cycles** --- nesting deeper than 10 levels is replaced with `[max depth reached]`, and an object that contains itself is replaced with `[circular reference]` where it repeats.
- **Dates** --- a `DateTimeInterface` becomes an ISO-8601 string (`2026-01-21T10:30:45+00:00`).
- **Enums** --- a backed enum becomes its value, a unit enum its case name.
- **`JsonSerializable`** --- becomes its `jsonSerialize()` result, normalized and redacted like any other value. If `jsonSerialize()` throws, the class name is written instead, so a log entry is never lost.
- **Exceptions** become structured data: `class`, `message`, `code`, `file`, `line`, `trace` and `previous`. The `trace` field is PHP's own trace string, so it follows `php.ini`: call arguments appear only when `zend.exception_ignore_args` is off. Parameters marked `#[SensitiveParameter]` always show as `Object(SensitiveParameterValue)`.

`LogRecord::interpolatedMessage()` treats an exception the same way. A `Throwable` context value (for example the `{exception}` placeholder) is rendered with class, message, location, trace and the previous chain. The trace follows `php.ini` the same way. In production use `php.ini-production` or set `zend.exception_ignore_args=1`; PHP with no `php.ini` loaded records arguments by default. Mark your own secret parameters with `#[SensitiveParameter]`. Other `Stringable` values still use their string form.

### Custom Formatters

Implement `LogFormatterInterface`:

```php title="app/logging/src/CompactFormatter.php"
<?php

declare(strict_types=1);

namespace App\Logging;

use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\LogRecord;

class CompactFormatter implements LogFormatterInterface
{
    public function format(
        LogRecord $record,
    ): string {
        return $record->level->upperName() . ' ' . $record->interpolatedMessage() . "\n";
    }
}
```

Then bind the interface to it in your app module. The binding replaces the formatter for both built-in handlers, whatever `log.formatter` says:

```php title="app/logging/module.php"
<?php

declare(strict_types=1);

use App\Logging\CompactFormatter;
use Marko\Log\Contracts\LogFormatterInterface;

return [
    'bindings' => [
        LogFormatterInterface::class => CompactFormatter::class,
    ],
];
```

A Preference on `LineFormatter`, `JsonFormatter` or `Logger` applies, and the replacement gets the configured values. A replacement with its own constructor must keep the parameters the module sets, or boot fails with an `ArgumentException`: `$format`, `$dateFormat`, `$escapeNewlines` and `$redactKeys` for `LineFormatter`, `$redactKeys` for `JsonFormatter`, and `$handlers`, `$channel` and `$minimumLevel` for `Logger`. A custom formatter does its own redaction and escaping: the ones described below belong to the built-in formatters.

### Custom Handlers

To log somewhere new (a database, a queue, an external service), implement `LogHandlerInterface` and add it to `log.handler_map`. The `Logger` has already applied the level threshold, so a handler writes every record it receives, and throws `LogWriteException` when it can't:

```php title="app/logging/src/Handler/DatabaseLogHandler.php"
<?php

declare(strict_types=1);

namespace App\Logging\Handler;

use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\LogRecord;

class DatabaseLogHandler implements LogHandlerInterface
{
    public function __construct(
        private LogFormatterInterface $logFormatter,
    ) {}

    public function handle(
        LogRecord $record,
    ): void {
        // Insert $record (or $this->logFormatter->format($record)) into your table
    }
}
```

```php title="config/log.php"
<?php

declare(strict_types=1);

use App\Logging\Handler\DatabaseLogHandler;

return [
    'handler_map' => [
        'database' => DatabaseLogHandler::class,
    ],
];
```

Then set `LOG_HANDLERS=file,database`. Handlers are resolved from the container, so constructor dependencies are autowired; add a `module.php` binding when construction needs config values.

### Line Format

The default `LineFormatter` uses the format `[{datetime}] {channel}.{level}: {message} {context}` and accepts custom format and date format strings via its constructor. The formatter neutralizes untrusted input before it reaches the log file:

- **Control characters** --- in the interpolated message, backslashes are escaped first (`\` becomes `\\`, so a literal `\n` in the input can never be confused with an escaped newline), then every C0 control, DEL, C1 control and the U+2028/U+2029 line terminators are written as escape sequences (`\t`, `\x1b`, `\u0085`, ` `, ...). An ANSI sequence in a value such as `"Login failed for {username}"` therefore cannot repaint an admin's terminal during `tail -f`. In the context JSON the same characters become `\uXXXX` escapes, so it stays valid JSON.
- **Newlines** --- the `escapeNewlines` boolean (default `true`, `log.escape_newlines`) controls whether CR and LF in the message are written as `\r` and `\n`, which prevents log line-injection where one message masquerades as several entries. Disable it only if a downstream log processor requires literal newlines; the other control characters are escaped regardless.
- **Redaction** --- the `redactKeys` list (`log.redact_keys`, default `password`, `password_confirmation`, `token`, `secret`, `api_key`, `authorization`, `cookie`) replaces the value of any matching context key with `[redacted]`. Matching ignores case, `-`, `_` and spaces, so `rememberToken`, `remember_token` and `Remember-Token` are one key. The credential words `password`, `token`, `secret`, `api_key`, `authorization` and `cookie` also match inside longer keys (`access_token`, `client_secret`, `X-Api-Key`, `rememberToken`), as long as the list names them. This over-redacts harmless keys such as `token_count`, which is intended. A custom list behaves as before for its own entries: each one matches only a key of that name. Keys match at any nesting depth, including the public properties of logged objects, and redaction happens before interpolation, so `{token}` in a message is masked too. Pass an empty list to disable it.

### Upgrade Note

- JSON output now shows an object's public properties where it used to show the class name.
- Line-format output prints dates as ISO-8601 strings.
- More keys are redacted by default: `cookie` is a new default, and the credential words now match inside longer keys.

## API Reference

### LoggerInterface

```php
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\LogLevel;

public function emergency(
    string $message,
    array $context = [],
): void;
public function alert(
    string $message,
    array $context = [],
): void;
public function critical(
    string $message,
    array $context = [],
): void;
public function error(
    string $message,
    array $context = [],
): void;
public function warning(
    string $message,
    array $context = [],
): void;
public function notice(
    string $message,
    array $context = [],
): void;
public function info(
    string $message,
    array $context = [],
): void;
public function debug(
    string $message,
    array $context = [],
): void;
public function log(
    LogLevel $level,
    string $message,
    array $context = [],
): void;
```

### Logger

The `LoggerInterface` implementation that `module.php` binds. Its handlers come from `LoggerFactory::handlers()` (built from `log.handlers`), and its channel and level from `LogConfig`:

```php
use Marko\Log\Logger;
use Marko\Log\LogLevel;
use Psr\Clock\ClockInterface;

public function __construct(
    array $handlers, // list<LogHandlerInterface>, at least one
    string $channel,
    LogLevel $minimumLevel,
    ClockInterface $clock,
);
```

### LogHandlerInterface

```php
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\LogRecord;

public function handle(LogRecord $record): void; // throws LogWriteException on failure
```

### JsonFormatter

```php
use Marko\Log\Formatter\ContextRedactor;
use Marko\Log\Formatter\JsonFormatter;

public function __construct(
    array $redactKeys = ContextRedactor::DEFAULT_KEYS,
    int $maxDepth = 10,
);
```

### LogFormatterInterface

```php
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\LogRecord;

public function format(LogRecord $record): string;
```

### LogLevel

```php
use Marko\Log\LogLevel;

public function severity(): int;
public function meetsThreshold(LogLevel $minimum): bool;
public function upperName(): string;
```

### LogRecord

```php
<?php

declare(strict_types=1);

namespace Marko\Log;

use Marko\Log\LogLevel;
use DateTimeImmutable;

readonly class LogRecord
{
    public LogLevel $level;
    public string $message;
    public array $context;
    public DateTimeImmutable $datetime;
    public string $channel;

    public function interpolatedMessage(): string;
    public function contextAsJson(): string;
}
```

### LogConfig

```php
use Marko\Log\Config\LogConfig;
use Marko\Log\LogLevel;

public function handlers(): array; // log.handlers resolved through log.handler_map: name => class
public function formatter(): string; // log.formatter: 'line' or 'json'
public function path(): string; // log.path, a relative path resolved against the project root; throws InsecureLogPathException inside public/
public function level(): LogLevel;
public function channel(): string;
public function format(): string;
public function dateFormat(): string;
public function maxFiles(): int; // log.max_files, days to keep log files, 0 keeps them forever
public function maxFileSize(): int;
public function unhandledExceptions(): bool; // log.unhandled_exceptions, default true
public function escapeNewlines(): bool; // log.escape_newlines, default true
public function redactKeys(): array; // log.redact_keys, list of context keys to mask
public function fileMode(): int; // log.file_mode, default 0600
public function dirMode(): int; // log.dir_mode, default 0700
```

`handlers()` throws `InvalidLogConfigException` for an empty list, an unknown or duplicate name, or a map entry that does not implement `LogHandlerInterface`, and `NoDriverException` when no handler package is installed. `redactKeys()` throws `InvalidLogConfigException` for an entry that is not a non-empty string; `fileMode()` and `dirMode()` throw it for a mode outside `0`--`0777`, and `maxFiles()` for a negative number.

### LogRetention

```php
use Marko\Log\LogRetention;

public function isExpired(string $file): bool;
public function delete(string $file): bool; // false when the file was already gone; throws LogWriteException when it cannot be deleted
```

The one rule for when a log file is old enough to delete, shared by `log:clear` and [`marko/log-file`](/docs/packages/log-file/#automatic-cleanup): it was last written to more than `log.max_files` days before the bound clock's now. With `0` no file expires. Inject it into a file handler of your own to follow the same setting.

### Exceptions

| Exception | Description |
|-----------|-------------|
| `LogException` | Base exception for all log errors --- includes `getContext()` and `getSuggestion()` methods |
| `InvalidLogLevelException` | Thrown when a log level string does not match any valid level |
| `InvalidLogConfigException` | Thrown when `log.handlers`, `log.handler_map`, `log.formatter`, `log.redact_keys`, `log.max_files`, `log.file_mode` or `log.dir_mode` holds an invalid value |
| `InsecureLogPathException` | Thrown by `LogConfig::path()` when `log.path` resolves to the project's `public/` directory or inside it |
| `LogWriteException` | Thrown when a handler cannot write a record (file permissions, a closed stream) |
| `NoDriverException` | Thrown when `LoggerInterface` is resolved but no handler package is installed |

## Related Packages

- [`marko/log-file`](/docs/packages/log-file/) --- the `file` handler, with rotation
- [`marko/log-stream`](/docs/packages/log-stream/) --- the `stream` handler (stderr/stdout), for containers
- [`marko/testing`](/docs/packages/testing/) --- `FakeLogger` for assertions in tests

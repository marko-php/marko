---
title: marko/process
description: Run external commands and capture their output --- with timeouts, typed results and a fake for tests.
---

Run external commands and capture their output --- with timeouts, typed results and a fake for tests. Inject `ProcessRunnerInterface`, pass a command as a list, and get back a `ProcessResult` with the exit code, stdout and stderr. The command runs without a shell, so arguments never need escaping. In tests, swap in [`FakeProcessRunner`](/docs/packages/testing/#fakeprocessrunner) from `marko/testing`.

The runner is for commands that run, finish and are waited for. It does not start background processes: use [`marko/queue`](/docs/packages/queue/) or the [scheduler's](/docs/packages/scheduler/) background tasks for those.

## Installation

```bash
composer require marko/process
```

The module binds `ProcessRunnerInterface` to `ProcOpenProcessRunner`. There is no configuration file. Timeouts need the `posix` extension, which PHP enables by default on Linux and macOS.

## Usage

### Running a Command

```php title="app/tools/src/RepositoryInfo.php"
<?php

declare(strict_types=1);

namespace App\Tools;

use Marko\Process\ProcessRunnerInterface;

class RepositoryInfo
{
    public function __construct(
        private ProcessRunnerInterface $processRunner,
    ) {}

    public function branch(
        string $directory,
    ): string {
        $result = $this->processRunner
            ->run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], workingDirectory: $directory)
            ->throwIfFailed();

        return trim($result->stdout);
    }
}
```

The first item is the executable, a path or a name looked up in the `PATH` of the current process. Every other item reaches the command exactly as it is. There is no shell in between, so spaces, quotes, `$HOME` and `;` have no special meaning, and user input cannot inject a second command.

Pipes, redirects and wildcards are shell features. When you need one, run the shell yourself and pass values as positional parameters, never inside the script:

```php
$this->processRunner->run(['sh', '-c', 'gzip -dc "$1" | wc -l', 'sh', $file]);
```

A value that starts with `-` can still be read as an option by the command itself. Put `--` before it when the command supports that.

### Handling Failures

A command that ran and failed is a result, not an exception:

```php
$result = $this->processRunner->run(['composer', 'audit']);

if (!$result->successful()) {
    // $result->exitCode, $result->stdout, $result->stderr
}
```

`successful()` is true for exit code `0` without a timeout. `throwIfFailed()` returns the result when it was successful and throws a `ProcessFailedException` otherwise. Its message has the command, the exit code and the end of stderr (or of stdout when stderr is empty), and its `result` property holds the whole result.

A command ended by a signal has exit code 128 plus the signal number, as a shell reports it: `137` for a process that was killed.

`run()` itself throws a `ProcessException` when the command cannot run at all:

- the executable does not exist or is not executable
- the working directory does not exist
- the command is empty, is not a list of strings, or has a NUL byte in an argument
- the timeout is zero or negative, or the `posix` extension is missing for a timeout

`ProcessFailedException` extends `ProcessException`, so one `catch` covers both.

### Limiting the Run Time

Without a timeout, `run()` waits as long as the command takes. Pass a `Duration` to set a limit:

```php
use Time\Duration;

$result = $this->processRunner->run(
    ['ffmpeg', '-i', $video, $output],
    timeout: Duration::fromSeconds(120),
);

if ($result->timedOut) {
    // $result->stdout and $result->stderr hold what was written so far
}
```

When the time is up, the command **and every process it started** receive `SIGTERM`. Whatever still runs after a grace period of 2 seconds is killed, so nothing is left behind. `timedOut` is then `true` and `successful()` is `false`, whatever the exit code. Change the grace period with `arguments` in your `module.php`:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Process\ProcOpenProcessRunner;
use Time\Duration;

return [
    'arguments' => [
        ProcOpenProcessRunner::class => [
            'gracePeriod' => static fn (): Duration => Duration::fromSeconds(10),
        ],
    ],
];
```

A `ProcessException` is thrown when a process cannot be ended, for example one that runs as another user after `sudo`.

Two things are outside the runner's reach:

- A process that detached itself before the timeout, because the process that started it had already exited. The operating system no longer links it to your command. The same applies to a process that is started during the shutdown and left behind at once.
- The end of your own PHP process. In a [queue job](/docs/packages/queue/), keep the timeout of the command shorter than the timeout of the job: a worker that stops at its job timeout exits at once and leaves the command running.

`run()` returns when the command exits. A background process that the command left behind on purpose is not waited for, and keeps running.

### Passing Input

`input` is written to the command's stdin, which is then closed:

```php
$result = $this->processRunner->run(['pandoc', '-f', 'markdown', '-t', 'html'], input: $markdown);
```

Without `input`, the command reads an empty stdin. It never waits for the terminal, so a command that asks a question gets end of file instead of hanging.

### Setting Environment Variables

The command inherits the environment of the current process. `env` adds variables to it and replaces existing ones:

```php
$this->processRunner->run(['pg_dump', $database], env: ['PGPASSWORD' => $password]);
```

Pass secrets this way, or through `input`. Arguments are visible to other users of the machine in the process list, and appear in the message of a `ProcessFailedException`.

A `PATH` in `env` is for the command. The executable itself is looked up in the `PATH` of the current process.

### Large Output

Output is kept in memory until the command ends. For a command that writes a lot, let it write to a file.

## Testing

[`FakeProcessRunner`](/docs/packages/testing/#fakeprocessrunner) returns the results you stub, records every command, and throws when a command has no stub:

```php
use Marko\Process\ProcessResult;
use Marko\Testing\Fake\FakeProcessRunner;

$processRunner = new FakeProcessRunner();
$processRunner->stub(['git', 'rev-parse'], new ProcessResult(stdout: "develop\n"));

$branch = new RepositoryInfo($processRunner)->branch('/srv/app');

expect($branch)->toBe('develop')
    ->and($processRunner)->toHaveRun(['git', 'rev-parse']);
```

## API Reference

### ProcessRunnerInterface

```php
use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessResult;
use Time\Duration;

// @throws ProcessException when the command is invalid, cannot start or cannot be ended
public function run(
    array $command,                  // list<string>: executable and arguments
    ?Duration $timeout = null,       // null: no limit
    ?string $workingDirectory = null, // null: the current directory
    array $env = [],                 // array<string, string>, added to the current environment
    ?string $input = null,           // written to stdin
): ProcessResult;
```

### ProcessResult

```php
use Marko\Process\Exceptions\ProcessFailedException;

public int $exitCode;
public string $stdout;
public string $stderr;
public bool $timedOut;
public array $command; // list<string>

public function __construct(
    int $exitCode = 0,
    string $stdout = '',
    string $stderr = '',
    bool $timedOut = false,
    array $command = [],
);
public function successful(): bool;
public function throwIfFailed(): self; // @throws ProcessFailedException
```

### ProcOpenProcessRunner

```php
use Time\Duration;

public function __construct(
    ?Duration $gracePeriod = null, // time between SIGTERM and SIGKILL after a timeout, null: 2 seconds
);
```

### ProcessArguments

```php
use Marko\Process\Exceptions\ProcessException;
use Time\Duration;

// The checks of run(), for your own ProcessRunnerInterface implementation. @throws ProcessException
public static function validate(
    array $command,
    ?Duration $timeout,
): void;
```

### Exceptions

| Exception | Thrown when |
|---|---|
| `ProcessException` | The command is invalid, cannot start, or cannot be ended after its timeout |
| `ProcessFailedException` | `throwIfFailed()` is called on a result that is not successful. Extends `ProcessException`; `$exception->result` is the `ProcessResult` |

## Related Packages

- [marko/testing](/docs/packages/testing/) --- `FakeProcessRunner`
- [marko/scheduler](/docs/packages/scheduler/) --- runs console commands on a schedule, also in the background
- [marko/queue](/docs/packages/queue/) --- runs work outside the request

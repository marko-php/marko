---
title: marko/roadrunner
description: RoadRunner application server driver for Marko — serves your application from one long-running PHP worker process instead of a new process per request.
---

RoadRunner application server driver for Marko — serves your application from one long-running PHP worker process instead of spawning a new PHP process per request (the PHP-FPM model). This trades the "everything resets automatically at the end of every request" guarantee of PHP-FPM for lower per-request overhead, in exchange for a set of rules about what a request handler is allowed to hold onto between requests. Read this page before deploying on RoadRunner — the failure mode when those rules are broken is a cross-user data leak, not a crash.

## Installation

```bash
composer require marko/roadrunner
composer require spiral/roadrunner-cli --dev
./vendor/bin/rr get-binary
```

`marko/roadrunner` requires `marko/core`, `marko/routing`, and `marko/config`. The `spiral/roadrunner-cli` package and `get-binary` step download the actual `rr` server binary, which is not a Composer package itself.

## Starting the Server

```bash
marko rr:serve
```

On first run, `rr:serve` writes a default `.rr.yaml` next to your project root (skipped if one already exists) and starts the server. The generated config points `server.command` at `php vendor/marko/roadrunner/worker.php` — the thin bootstrap script this package ships that boots your application once and then serves every subsequent request from the same process.

Pass `--config` to use a config file at a different path. A relative path resolves against the project root; an absolute path (Unix, Windows drive or UNC) is used as given:

```bash
marko rr:serve --config=config/rr.production.yaml
```

## The Generated `.rr.yaml`

```yaml title=".rr.yaml"
version: "3"

server:
  command: "php vendor/marko/roadrunner/worker.php"
  relay: pipes
  env:
    MARKO_BASE_PATH: "/path/to/your/project"

http:
  address: 0.0.0.0:8080
  max_request_size: 16
  static:
    dir: public
    forbid:
      - .php
      - .htaccess
  pool:
    max_jobs: 64
    supervisor:
      max_worker_memory: 128
```

| Key | Why it's set |
| --- | --- |
| `http.static.dir: public` | Serves files under `public/` directly from RoadRunner instead of routing every asset request through PHP — the same role `.htaccess`/nginx static-file rules play in front of PHP-FPM. `.php` and `.htaccess` are explicitly forbidden from static serving so a request can never fetch application source. |
| `http.max_request_size: 16` | Largest request body, in megabytes, that RoadRunner accepts. RoadRunner's own default is unlimited, and the worker copies the whole body into memory before routing, so without a limit an unauthenticated client could exhaust memory with a large body. A larger body is answered with `413 Request Entity Too Large` by RoadRunner before it reaches PHP. Set from `roadrunner.max_request_size` (env `ROADRUNNER_MAX_REQUEST_SIZE`, default `16`). See [Request Size Limit](#request-size-limit). |
| `pool.max_jobs: 64` | Recycles each worker after 64 requests. A safety net for any per-request state that isn't cleaned up — including a leak in a third-party package this driver has no visibility into — bounding how many requests a single leaking worker can affect before it is replaced. |
| `pool.supervisor.max_worker_memory: 128` | Kills and replaces a worker once its RSS passes 128 MB. Same rationale as `max_jobs`: bound the blast radius of an undetected leak rather than let one worker grow unbounded for the life of the server. |
| `server.env.MARKO_BASE_PATH` | Tells `worker.php` where your project root is. Required because the worker script ships *inside* this package at `vendor/marko/roadrunner/worker.php`, and under a Composer path repository `vendor/marko/roadrunner` is a symlink — `__DIR__` inside the script would resolve through the symlink into the package's own source tree, not your project. See `Marko\Roadrunner\Worker\BasePathResolver`, which resolves this env var first, then the loaded Composer autoloader's own (never-symlinked) path, before falling back to the current working directory. |

Both `max_jobs` and `max_worker_memory` exist because a worker running under this driver is not disposable the way a PHP-FPM process is — see [Reset Lifecycle](#reset-lifecycle-and-the-stateful-singleton-rule) below for what the framework itself resets automatically, and why these config values remain a backstop rather than the primary defense.

## Request Size Limit

The generated `.rr.yaml` sets `http.max_request_size` (in megabytes) from the `roadrunner.max_request_size` config key, which reads the `ROADRUNNER_MAX_REQUEST_SIZE` environment variable and defaults to `16`:

```php title="config/roadrunner.php"
return [
    'max_request_size' => 16,
];
```

A request body larger than the limit is answered with `413 Request Entity Too Large` by RoadRunner and never reaches PHP. Applications that accept uploads larger than 16 MB must raise the value.

The whole body still arrives in the worker's memory in one piece, so keep `max_request_size` well below the worker's memory. `post_max_size` does not apply under RoadRunner: this limit is the only one. A controller can read the body without making a second copy: `$request->copyBodyTo($file)` and `$request->bodyStream()` pass on the stream RoadRunner built, instead of casting it to a string. That avoids the second copy, not the first.

An existing `.rr.yaml` is never rewritten. When upgrading, add `max_request_size: 16` under `http:` yourself, or delete the file and let `rr:serve` regenerate it.

## Do Not Write to STDOUT

RoadRunner's default worker relay is pipes over STDIN/STDOUT, carrying the goridge binary protocol between the worker process and the RoadRunner server. Any unstructured bytes written to STDOUT — `echo`, `print`, `var_dump()`, `print_r()`, `dd()`, an accidental top-level `<?php ?>` output, a framework error handler that echoes — corrupt that protocol stream.

This driver buffers all output produced while handling a request (`ob_start()` around every request, discarded rather than flushed) specifically so a stray `echo` cannot corrupt the relay — but the practical effect for a developer is that the output simply **vanishes**. There is no error, no warning, and nothing in the response body. If you are debugging with `var_dump()` and see nothing, this is why.

Use instead:

- The logger (`Marko\Log\Contracts\LoggerInterface`, from `marko/log` with a handler package such as `marko/log-file`). The worker also replaces the framework's own exception handler with one that reports to STDERR rather than echoing, or through `Psr\Log\LoggerInterface` when your application binds one (no Marko package does) (`Marko\Roadrunner\Worker\WorkerSafeExceptionHandler`).
- `fwrite(STDERR, ...)` directly. RoadRunner captures a worker's STDERR as worker logs — it is the one stream a worker may write to freely.

Unexpected exceptions need no logging of your own. With [`marko/log`](/docs/packages/log/#unexpected-exceptions) installed they are in the app's log, and the worker then doesn't write them to STDERR a second time. Without `marko/log`, or with `LOG_UNHANDLED_EXCEPTIONS=false`, the worker writes them to STDERR. To have them in the app's log and in the worker's output, use `LOG_HANDLERS=file,stream`.

## Reset Lifecycle and the Stateful Singleton Rule

**Request-scoped state held in a singleton is a cross-user leak under this worker.** PHP-FPM makes this rule invisible: every request gets a fresh process, so a singleton that caches "the current session" or "the currently authenticated user" quietly starts over each time. Under one long-running worker process, the same singleton instance serves every request, so anything it caches from request A is still sitting there when request B — a different user — is handled next, unless something explicitly clears it.

Before handling each request, `Marko\Roadrunner\Worker\WorkerRequestHandler` calls `Marko\Core\RequestStateResetter`, which resets every already-resolved instance implementing `Marko\Core\Contracts\ResettableInterface`, discovered via `ContainerInterface::resolvedInstances()`, including one behind a plugin proxy — never a hardcoded per-package list, and never forcing a service to be constructed just to reset it. Instances are reset in a fixed, deterministic order (`ksort()`ed by container binding identifier), so reset behavior never depends on which services happened to be resolved first for a given request.

The reset runs **before** each request, not after: a request that throws, or a worker that is killed mid-request, must never be allowed to hand stale state forward into the *next* request. If a `reset()` call itself throws, that failure propagates and fails the current request with a 500 rather than being swallowed — silently continuing past a failed reset would itself be the cross-user leak this mechanism exists to prevent.

**If you write a module with a singleton that caches anything derived from the current request** (the logged-in user, session data, per-request shared view props, an open transaction, …), implement `ResettableInterface` and clear that state in `reset()`. Worked examples fixed for exactly this reason:

- **`Session`** and **`SessionGuard`** (`marko/session`, `marko/authentication`) — `reset()` clears the cached session id, session data, and cached authenticated user, so the next request starts from a clean slate regardless of which user or session the previous request belonged to.
- **`Translator`** (`marko/translation`) — `reset()` restores the configured locale, so a `setLocale()` call in one request does not carry into the next. Loaded translation groups are kept, because they are not request state.
- **`HttpExceptionResponderRegistry`** (`marko/routing`) — `reset()` forgets the built [HTTP exception responders](/docs/packages/routing/#http-exception-responders), so each request builds them again and a responder never keeps state from an earlier request.
- **`Inertia::$shared`** (`marko/inertia`) — `share()` merges values into `$shared` for every subsequent `render()` call. Without a reset, data shared by one request's middleware (e.g. the current user) would still be present — and visible — in the next request's Inertia response. `reset()` clears `$shared` between requests.

`ReadWriteConnection` (`marko/database-readwrite`) also implements `ResettableInterface` for the same underlying reason, covered in more detail in [`marko/database-readwrite`'s Long-Running Processes section](/docs/packages/database-readwrite/#long-running-processes) — sticky-write routing state and any transaction left open by a request that threw before `commit()`/`rollback()` are exactly the kind of per-request state this section describes, just for a database connection rather than a session.

The same reset runs outside HTTP: `queue:work` resets before each job ([State Reset Between Jobs](/docs/packages/queue/#state-reset-between-jobs)) and `schedule:work` before each scheduler run, so these singletons need no extra handling for long-running queue and scheduler processes.

This driver is the only place in the monorepo that runs `packages/*/src` code under PHPStan level 6 outside `marko/core` — deliberately, since a type error here is a plausible path to a cross-user security bug rather than an ordinary bug.

Some state lives for the whole worker on purpose. Keep these in mind when extending the framework:

- **Admin sections** (`marko/admin`) are built once and live as long as the worker. A section must not keep request or user data in its properties.
- **Custom casts** — `CastResolver` caches one instance per `CastInterface` class for the worker's lifetime, so a custom cast must be stateless (the built-in casts are).
- **Login throttle counts** (`marko/authentication`) live in the cache, keyed by login identifier and client, so they persist across requests by design. With the array cache driver ([`marko/cache-array`](/docs/packages/cache-array/)) each worker counts on its own.
- **Values in `marko/cache-array`** are not cleared between requests. An expired entry is removed only when it is read again, so memory grows with the number of keys. Use another cache driver in a long-running worker.
- **Database server detection** — `MySqlServer` caches whether it is talking to MySQL or MariaDB (and the version) for the worker's lifetime. Restart workers after moving the database to a different server type.

## The Session Cookie Caveat

`Marko\Session\Middleware\SessionMiddleware` only attaches a `Set-Cookie` header to the `Response` when the outgoing session id **differs** from the id the request came in with, when the cookie is due for renewal (more than half of the session lifetime has passed since it was last sent), or to clear the cookie when the session becomes empty. It sends none when `save()` returns `false` because another request destroyed the session meanwhile. On other repeat requests with an unchanged session id, no `Set-Cookie` header is added.

This means the `Response` object is **not** a complete picture of session state on a repeat request — the absence of a `Set-Cookie` header does not mean the session is empty or unused, only that its id did not change and its cookie was not due for renewal during this request. Anything inspecting session state from the response alone (a test assertion, a debugging tool, custom middleware) must account for this instead of treating a missing cookie as "no session."

## File Uploads

Multipart uploads work the same as under PHP-FPM. `Marko\Roadrunner\Http\Psr7RequestBridge` maps every PSR-7 uploaded file on the incoming request to a `Marko\Routing\Http\UploadedFile`, keeping nested and multi-file (`name="photos[]"`) fields, so controllers read them with `$request->file()` / `$request->files()` — see [Handling File Uploads](/docs/packages/routing/#handling-file-uploads).

RoadRunner writes each upload to its own temporary file and hands the worker a stream opened on it; the bridge reuses that file path directly, with no copy. A stream that is not backed by a local file is copied to a temporary file the bridge owns, and `WorkerRequestHandler` calls the bridge's `removeTemporaryFiles()` after every request — including one that throws — so a long-running worker never accumulates upload files. Move an upload with `moveTo()` during the request if you want to keep it. Under the worker SAPI (`cli`), `moveTo()` uses `rename()` rather than `move_uploaded_file()`.

Because the worker runs under the `cli` SAPI, `marko/media` would otherwise trust every path. The bridge therefore activates `Marko\Core\Upload\UploadedPathRegistry` and registers each upload's temporary path, so media's uploaded-file check trusts only the paths registered for the current request. The registry is a shared singleton and is reset with the other `ResettableInterface` instances before each request.

A request body larger than `http.max_request_size` (16 MB by default) is rejected with a 413 before it reaches the worker, so raise [the limit](#request-size-limit) for larger uploads. A large raw body (not a multipart upload) is already in the worker's memory by then. Read it with `copyBodyTo()` or `bodyStream()` to avoid a second copy, and keep the limit well below the worker's memory.

An upload RoadRunner rejected (for example, larger than its `http.uploads` limits) arrives as an `UploadedFile` whose `isValid()` is `false`, with the PSR-7 error code in `error()`.

## File Downloads and Streamed Responses

`FileResponse` and `StreamedResponse` (routing's [`StreamedResponseInterface`](/docs/packages/routing/#file-and-streamed-responses)) work under RoadRunner. Their `body()` is empty, so `Marko\Roadrunner\Http\Psr7ResponseBridge` runs `sendBody()` against a `Psr7StreamOutputStreamer`, which writes each chunk into the PSR-7 body stream instead of echoing it. A `FileResponse` keeps the status and headers it computed from the request, so ranged requests get `206 Partial Content` with `Content-Range` and only the requested bytes, conditional requests get `304 Not Modified` with no body, and `HEAD` requests never run the body at all.

The worker answers only once the whole body is collected: it goes into a `php://temp` stream (in memory up to 2 MB, then a temporary file), and the client receives nothing until the callback or file read finishes. That suits downloads and generated exports of moderate size. For very large media, put a web server in front and use [`X-Sendfile`/`X-Accel-Redirect` offload](/docs/packages/routing/#offloading-files-to-the-web-server); the offload header passes through the bridge unchanged.

Server-sent events need a connection that stays open, which a buffered worker cannot give. The bridge throws `StreamingResponseException` for any response whose `Content-Type` is `text/event-stream` (see `marko/sse` under [What Is Not Supported](#what-is-not-supported)).

## What Is Not Supported

### `marko/sse`

Server-sent events stream a response for the life of the connection via `ob_end_flush()`/`flush()` — incompatible with a worker that must return control to the accept loop after each response. `Marko\Roadrunner\GuardRails\UnsafePackageChecker` refuses to boot when `marko/sse` is installed, unless the package is explicitly acknowledged:

```php title="config/roadrunner.php"
return [
    'acknowledged_unsafe_packages' => ['marko/sse'],
];
```

Acknowledging the package downgrades the boot-time refusal to a warning on STDERR — it does **not** make SSE work. `Marko\Roadrunner\Http\Psr7ResponseBridge` still throws `StreamingResponseException` per request whenever a `text/event-stream` response reaches it, so an acknowledged install still fails loudly on every SSE route rather than silently truncating the stream. Only acknowledge `marko/sse` if it is installed for a reason unrelated to this worker (e.g. served by a separate FPM pool, a transitive dependency, or a retired endpoint) — not to make SSE routes work under RoadRunner.

### `marko/debugbar`

A dev-only tool that reads `$_SERVER` directly (stale under a worker — those values are frozen at whatever the worker process started with, not per-request) and calls `ob_start()` once at boot without a matching per-request `ob_end_*()`, which then captures output from every request that follows in the same worker process. `UnsafePackageChecker` only warns for `marko/debugbar` (never refuses) — do not enable it in a worker-served production environment.

## API Reference

### `Marko\Roadrunner\Worker\WorkerRequestHandler`

Drives the RoadRunner accept loop: resets resolved `ResettableInterface` instances, bridges the incoming PSR-7 request, routes it through the already-booted application, bridges the response back, converts any thrown exception into a 500 and keeps serving. The 500 response shows the exception and its trace only in a development environment (`development`, `dev` or `local`, with `MARKO_ENV` read before `APP_ENV`). See [Application Environment](/docs/packages/core/#application-environment).

### `Marko\Roadrunner\Worker\BasePathResolver`

Resolves the project's base path for the packaged `worker.php`, in order: the `MARKO_BASE_PATH` environment variable, then the loaded Composer autoloader's own (symlink-independent) directory, then the current working directory.

### `Marko\Roadrunner\Http\Psr7RequestBridge` / `Psr7ResponseBridge`

Convert between PSR-7 messages and `Marko\Routing\Http\Request`/`Response`. `Psr7RequestBridge` hands the request body to `Request` as a stream: it detaches a `Nyholm\Psr7\Stream` and passes its resource on, and casts any other PSR-7 stream to a string. Bridging the same PSR-7 request twice throws, because the first call takes the stream. It maps PSR-7 uploaded files to `Marko\Routing\Http\UploadedFile`; `removeTemporaryFiles()` deletes any temporary upload files it had to write. When building `$_SERVER`, it drops any request header whose name contains an underscore (e.g. `X_Forwarded_For`), matching nginx's default `underscores_in_headers off` behaviour in front of PHP-FPM. Without this, `X_Forwarded_For` and `X-Forwarded-For` would both map to `HTTP_X_FORWARDED_FOR`, letting a client override a proxy-set header and spoof the client IP or scheme. Send custom headers with dashes, not underscores. `Psr7ResponseBridge` consumes `Response::headerLines()` and uses `withAddedHeader()` for `Set-Cookie` so multiple cookies on one response are preserved rather than overwritten. It takes no constructor arguments. It collects the body of any `StreamedResponseInterface` (`FileResponse`, `StreamedResponse`) into a PSR-7 stream through `Psr7StreamOutputStreamer`, and throws `StreamingResponseException` for a server-sent events response (see [File Downloads and Streamed Responses](#file-downloads-and-streamed-responses)).

### `Marko\Roadrunner\GuardRails\UnsafePackageChecker`

| Method | Description |
| --- | --- |
| `check(): array` | Reads `ModuleRepositoryInterface`; throws `UnsafePackageException` if `marko/sse` is installed and not acknowledged via `roadrunner.acknowledged_unsafe_packages`; returns warning strings for an acknowledged `marko/sse` or an installed `marko/debugbar`. |

### `Marko\Roadrunner\Config\RrYamlTemplate`

| Method | Description |
| --- | --- |
| `render(string $basePath, int $maxRequestSize): string` | Renders the default `.rr.yaml` contents documented above, with `$basePath` interpolated into `server.env.MARKO_BASE_PATH` and `$maxRequestSize` (megabytes) into `http.max_request_size`. |

### `rr:serve`

| Option | Default | Description |
| --- | --- | --- |
| `--config` | `.rr.yaml` | Path to the RoadRunner config file. Generated from `RrYamlTemplate` on first run if it doesn't already exist. |

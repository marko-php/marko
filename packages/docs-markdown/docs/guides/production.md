---
title: Going to Production
description: Prepare, deploy, and operate a Marko application in production, step by step.
---

This guide takes a Marko application from a working development setup to a running production server. It follows the order you work in: what to decide before the first deploy, the deploy steps, the processes that run next to the app, and how to operate it afterwards. Each point links to the package page that has the detail.

Commands are written as `marko ...`. On a server without the global CLI, run the project's own `vendor/bin/marko` instead. Run every command from the project root, as the user that serves the application.

## Before the First Deploy

### Requirements

Marko needs PHP 8.6.0 or later and Composer 2. Start from the [installation requirements](/docs/getting-started/installation/#requirements). Some packages need more:

| Extension | Needed by |
|---|---|
| `fileinfo` | `marko/routing`, `marko/filesystem-local` |
| `openssl` | `marko/encryption-openssl` |
| `pdo` and the driver for your database | `marko/database-pgsql`, `marko/database-mysql`, `marko/database-sqlite` |
| `pcntl` | `marko/queue` --- job timeouts and graceful shutdown of `queue:work` |
| `posix` | `marko/process` --- command timeouts. Also the owner check of the discovery cache |
| `gd` or `imagick` | `marko/media-gd`, `marko/media-imagick` |

Composer checks the extensions that a package requires during `composer install`. It does not check `pcntl` and `posix`, which are only suggested, or the PDO driver for MySQL or PostgreSQL. Check those yourself with `php -m`.

### Environment

`AppEnvironment` decides which environment the app runs in. It reads `MARKO_ENV` first, then `APP_ENV`.

| Value | Meaning |
|---|---|
| `production`, `prod`, or not set | Production |
| `development`, `dev`, `local` | Development: detailed errors, no discovery cache, and `db:migrate` generates migrations |
| `testing`, `test` | Testing |
| Anything else, such as `staging` | None of the above. Error pages hide their details and the discovery cache is used, as in production. Destructive database commands need `--force` |

An app with no environment set runs as production, so a server that forgets the variable is still safe. Set it anyway:

```bash title=".env"
APP_ENV=production
APP_URL=https://example.com
```

`APP_URL` is the base of the absolute URLs that `marko/routing` generates. It is never taken from the request's `Host` header.

With [`marko/env`](/docs/packages/env/) installed, Marko loads `.env` from the project root at every boot. The file is optional, and a real environment variable always wins over the same name in `.env`. Use either one:

- **A `.env` file on the server.** The skeleton's `.gitignore` leaves `.env` out of the repository, so create it on the server and keep it between releases.
- **Real environment variables.** Set them in the container, the platform, or the web server, and ship no `.env`.

`APP_DEBUG` does not control error pages. It is only the default of `debugbar.enabled`, and [`marko/debugbar`](/docs/packages/debugbar/#production-hard-stop) stays off in production unless `DEBUGBAR_ALLOW_PRODUCTION` is set.

### Keys

Two secrets are empty in a new app. Generate them once per environment and keep them out of the repository.

| Variable | Needed for | Command |
|---|---|---|
| `ENCRYPTION_KEY` | The file and Redis cache drivers, queues, and encrypted columns | `marko encryption:key` |
| `URL_SIGNING_KEY` | Signed URLs, such as email verification links | `marko routing:signing-key` |

With a `.env` file on the server, let the command write the value:

```bash
marko encryption:key --write
marko routing:signing-key --write
```

`--write` refuses when there is no `.env` file, when the variable already has a value, or when the server's real environment sets the variable. Without `--write` the command prints the key, so you can store it as a secret on your platform. Use a separate key for each variable.

To replace a key later, see [Rotating the Key](/docs/packages/encryption/#rotating-the-key) and [The signing key](/docs/packages/routing/#the-signing-key). After a change, rebuild the discovery cache and restart the workers.

### Config Is Checked at Boot

Config files read the environment through `Marko\Config\Env`, which fails the boot when a value has the wrong type or is out of range. Every class with a named `#[ConfigSection]` is built once during a live boot, so a missing key stops the boot and not the first request that needs it. See [Checked at boot](/docs/packages/config/#checked-at-boot).

A boot from the discovery cache does not check again. `marko discovery:cache` does, which is one reason to run it on every deploy.

Marko ships no database, SMTP, or S3 variable names. Your own config files choose them: see the [Database](/docs/guides/database/#setup), [Mail](/docs/guides/mail/), and [File Storage](/docs/guides/file-storage/) guides.

### Choose Drivers

A driver is chosen by the package you install. Some drivers keep their data on the local disk, which only works on one server.

| Concern | One server | Several servers |
|---|---|---|
| Cache | `marko/cache-file` (`storage/cache`) | `marko/cache-redis` |
| Sessions | `marko/session-file` (`storage/sessions`) | `marko/session-database` |
| Queue | `marko/queue-database`, `marko/queue-redis`, `marko/queue-rabbitmq` | The same three |
| Files | `marko/filesystem-local` | `marko/filesystem-s3` |
| Logs | `marko/log-file` (`storage/logs`) | `marko/log-stream` |
| Page cache | `marko/page-cache-file` (`storage/page-cache`) | Each server keeps its own copy |

Some packages are for development only:

- `marko/queue-sync` runs jobs inline, inside the request. Install a real queue driver for production.
- `marko/cache-array` lives as long as the PHP process.
- `marko/mail-log` stops the boot in production unless `MAIL_LOG_ALLOW_PRODUCTION` is set. Install [`marko/mail-smtp`](/docs/packages/mail-smtp/).
- `marko/errors-advanced` shows its detailed page in development only. Everywhere else it shows a generic page, like `marko/errors-simple`.
- Keep `marko/devserver`, `marko/debugbar`, and `marko/testing` in `require-dev`. If production code uses an attribute from a package that is only in `require-dev`, `discovery:cache` fails after `composer install --no-dev`: move that package to `require`.

The rate limiter and the scheduler's `onOneServer()` use the cache. With several servers they need `marko/cache-redis`, so every server counts and locks in the same place.

Driver packages that store data in the database ship an entity for their tables: `sessions` for `marko/session-database`, `jobs` and `failed_jobs` for `marko/queue-database`. Run `marko db:migrate` in development to generate the migration, and commit it. Production only applies committed migration files.

### Web Server

- **Document root.** Point the web server at `public/`. Every request that is not a file in that directory goes to `public/index.php`. Nothing else in the project may be reachable from the web.
- **HTTPS.** The session cookie is sent with the `Secure` flag by default (`session.cookie.secure`), so browsers only return it over HTTPS.
- **Writable directories.** The application user must be able to write `storage/`. Marko writes log files with mode `0600` and the discovery cache with mode `0600`, so run the web server's PHP, the workers, the scheduler, and the deploy commands as the same user.
- **Behind a proxy or load balancer.** List the proxy in `ROUTING_TRUSTED_PROXIES`. Without it, Marko sees the proxy as the visitor: rate limits, signed URLs, the page cache, and HSTS then use the wrong address, scheme, or host.

```bash title=".env"
ROUTING_TRUSTED_PROXIES=10.0.0.1,172.16.0.0/12
```

The proxy must set or remove every forwarded header. See [Behind a Proxy](/docs/packages/routing/#behind-a-proxy) for the rules and an nginx example.

### Security Headers, CORS, and Rate Limits

- [`marko/security`](/docs/packages/security/#security-headers) adds security headers to every response. Review the default `content_security_policy` under `headers` in `config/security.php`. `Strict-Transport-Security` is only sent on HTTPS responses.
- [`marko/cors`](/docs/packages/cors/) allows no origin by default. Set `CORS_ALLOWED_ORIGINS` to the origins of your front end.
- [`marko/ratelimiter`](/docs/packages/ratelimiter/) limits requests per client on the routes that use `RateLimitMiddleware`. The defaults are 60 requests per 60 seconds.

## Deploy Steps

Run these in order for every release.

1. **Put the new code on the server**, including the committed migration files.
2. **Build the front-end assets**, if the app uses [`marko/vite`](/docs/packages/vite/#production-mode). Outside development, `marko/vite` reads the manifest in `public/build`, and a missing manifest is an error.
3. **Install dependencies** without development packages.
4. **Set the environment**: the `.env` file or the real variables. On the first deploy, generate the [keys](#keys).
5. **Compile the discovery cache.** This step also checks config, plugins, routes, and missing classes, as a live boot does. A failed run leaves the old cache file as it was.
6. **Apply the migrations.**
7. **Compile the templates**, if the app has a view driver.
8. **Restart the long-running processes**, so they load the new code.

```bash
npm run build
composer install --no-dev --optimize-autoloader
marko discovery:cache
marko db:migrate
marko view:cache
marko queue:restart
```

The order matters:

- `discovery:cache` comes directly after `composer install`. The cache stores a fingerprint of the installed packages, the module directories, and the root config files. Once they change, every boot from the old cache fails with a `DiscoveryCacheException` until the cache is rebuilt. Only `discovery:cache` and `discovery:clear` ignore the existing cache. When you deploy over the running release, web requests fail in the same way from the moment the new code lands until `discovery:cache` has finished.
- `view:cache` comes after `discovery:cache`. Run it on the server, at the path the app runs from, because compiled templates are stored by the absolute path of the template.
- `queue:restart` comes last, when the new code is in place.

Notes on single steps:

- **Discovery cache.** The file is `storage/cache/discovery.php`. It holds the resolved config, secrets included, and Marko refuses to load it when the file or its directory is world-writable or owned by another user. See [Discovery Cache](/docs/packages/core/#discovery-cache).
- **Environment changes.** Config values are fixed when the cache is built. After you change an environment variable that a config file reads, run `marko discovery:cache` again. Until then, the first config read fails and names the variable.
- **Migrations.** Outside development, `db:migrate` applies the committed files and never generates new ones. It warns when the entities and the database differ. Check what is pending with `marko db:status`. See [Environment Behaviour](/docs/packages/database/#environment-behaviour).
- **Seeders.** `db:seed`, `db:rollback`, `db:reset`, and `db:rebuild` are refused in production, even with `--force`. Put data that production needs in a migration.
- **Templates.** Turn off the modification-time check in production:

```php title="config/view.php"
<?php

declare(strict_types=1);

return [
    'auto_refresh' => false,
];
```

Some steps are only needed once, or only with certain packages:

- **Public files.** `marko storage:link` creates the `public/storage` link to `storage/public`, so files on the `public` disk have a URL. Run it once from the project root. It exits with status 1 when the link already exists, so leave it out of a script that stops on the first error.
- **Admin permissions.** With [`marko/admin-auth`](/docs/packages/admin-auth/#syncing-permissions-to-the-database), run `marko admin-auth:permissions:sync` after `db:migrate` when a release adds or changes permissions.

## Run Alongside the App

### Queue Workers

A worker is a long-running process. Run it under a process supervisor that starts it again when it exits, such as systemd, Supervisor, or a container restart policy:

```bash
marko queue:work --memory=128 --max-time=3600
```

- `--memory`, `--max-jobs`, and `--max-time` let the worker exit with status 0 after its current job, so the supervisor replaces it regularly.
- The job timeout (`--timeout`, or `queue.timeout`) must be below `queue.retry_after`, or `queue:work` refuses to start.
- With the `pcntl` extension, a worker that receives SIGTERM or SIGINT finishes its job first. Without it, the signal stops the worker in the middle of a job and no timeout is enforced.
- List queues in priority order with `--queue=high,default`.

A running worker keeps the code it started with. `marko queue:restart` tells every worker to exit after its current job, and the supervisor starts new ones. By default the signal is a file, `storage/queue/restart`, which reaches the workers on one host. For workers on several hosts, install `marko/cache` with `marko/cache-redis` and set this on every host:

```bash title=".env"
QUEUE_RESTART_SIGNAL_DRIVER=cache
```

See [Restarting Workers After a Deploy](/docs/packages/queue/#restarting-workers-after-a-deploy).

### Scheduled Tasks

With [`marko/scheduler`](/docs/packages/scheduler/), add one cron entry for the application user:

```
* * * * * cd /path/to/project && marko schedule:run
```

`schedule:run` exits with status 1 when a task fails. In a container without cron, run `marko schedule:work` as a supervised foreground process instead.

When several servers run the scheduler, every due task runs on each of them. Call `onOneServer()` on a task that must run once. It needs a lock store that all servers share, which is `marko/cache-redis`. See [Running on Several Servers](/docs/packages/scheduler/#running-on-several-servers).

Schedule the cleanup commands of the packages you use:

```php title="app/ops/module.php"
<?php

declare(strict_types=1);

use Marko\Scheduler\Schedule;

return [
    'boot' => function (Schedule $schedule): void {
        $schedule->command('session:gc')->hourly();
        $schedule->command('auth:clear-tokens')->daily();
        $schedule->command('auth:clear-reset-tokens')->daily();
    },
];
```

| Command | Package | Removes |
|---|---|---|
| `session:gc` | `marko/session` | Expired sessions |
| `auth:clear-tokens` | `marko/authentication` | Expired remember-me tokens |
| `auth:clear-reset-tokens` | `marko/authentication` | Expired password reset tokens |

### Long-Running Servers

Under PHP-FPM, every request starts a new process and nothing needs to be restarted after a deploy. These commands start processes that stay up:

| Command | Package | Purpose |
|---|---|---|
| `rr:serve` | [`marko/roadrunner`](/docs/packages/roadrunner/) | Serves HTTP from workers that boot the app once |
| `broadcasting:serve` | [`marko/broadcasting-amphp`](/docs/packages/broadcasting-amphp/) | Server-sent events server |
| `pubsub:listen` | [`marko/amphp`](/docs/packages/amphp/) | Pub/sub subscriber |
| `queue:work` | [`marko/queue`](/docs/packages/queue/) | Queue worker |
| `schedule:work` | [`marko/scheduler`](/docs/packages/scheduler/) | Scheduler in the foreground |

Run each one under a process supervisor. Only queue workers have a restart command. Restart the others through the supervisor after every deploy, and after a key or environment change.

In these processes, one PHP process handles many requests or jobs, so state in a singleton lives on from one to the next:

- Marko resets every resolved service that implements `ResettableInterface` before each RoadRunner request, each queue job, and each `schedule:work` run. The session, the authenticated user, and open database transactions are covered.
- A singleton of your own that keeps data from the current request must implement `ResettableInterface` too. See [Reset Lifecycle](/docs/packages/roadrunner/#reset-lifecycle-and-the-stateful-singleton-rule).
- Under RoadRunner, do not write to STDOUT, and keep `LOG_STREAM_TARGET` at its default, `php://stderr`.
- `marko/sse` does not work under RoadRunner, and the RoadRunner worker refuses to boot while it is installed.
- The discovery cache only shortens the start of a worker, because the app boots once per worker. Build it all the same.

## Operating the App

### Logs

`LOG_HANDLERS` picks where records go. Choose by where the app runs:

| Where | Setting |
|---|---|
| A server you SSH into | `LOG_HANDLERS=file` |
| A container or a PaaS | `LOG_HANDLERS=stream`, with `LOG_FORMATTER=json` for the log collector |
| Both | `LOG_HANDLERS=file,stream` |

- The `file` handler writes to `storage/logs` (`LOG_PATH`), one file per day. It deletes files older than `LOG_MAX_FILES` days, 30 by default. `marko log:clear --days=7` deletes old files by hand.
- `LOG_LEVEL` is the minimum level, and the default is `debug`. Raise it in production if you do not want debug records, for example `LOG_LEVEL=info`.
- Values of context keys such as `password`, `token`, and `secret` are written as `[redacted]`.
- Stack traces follow `php.ini`. Set `zend.exception_ignore_args=1`, as `php.ini-production` does, so call arguments stay out of the log.

The settings are part of the compiled config, so run `marko discovery:cache` after you change them. See [Logging in Production](/docs/guides/logging/#logging-in-production).

### Errors

Outside development, Marko turns `display_errors` off during boot and answers an unexpected exception with a generic `500`: `Server Error`, or `{"message":"Server Error"}` when the request wants JSON. The message, the file, and the trace never reach the visitor.

- With `marko/log` installed, every unexpected exception that nothing handles during a request is logged once, at level `error`. `LOG_UNHANDLED_EXCEPTIONS=false` turns that off.
- An exception during boot, before the log is ready, goes to PHP's `error_log`.
- To send exceptions to a service such as Sentry, add a class to `error_reporters` in `config/routing.php`. See [Reporting Unexpected Exceptions](/docs/guides/error-handling/#reporting-unexpected-exceptions).
- A `marko` command that fails exits with a non-zero status, so a deploy script can stop on it.

### Deprecations

Marko writes each distinct deprecation your app triggers to `storage/deprecations.log`, in production too. The application user must be able to write it, and each server keeps its own file. Read it before an upgrade. See [Deprecation Log](/docs/packages/errors-simple/#deprecation-log).

### Health Checks

[`marko/health`](/docs/packages/health/) adds `GET /health` for load balancers and monitoring. No check runs until you list one:

```php title="config/health.php"
<?php

declare(strict_types=1);

use Marko\Health\Checks\CacheHealthCheck;
use Marko\Health\Checks\DatabaseHealthCheck;

return [
    'checks' => [
        DatabaseHealthCheck::class,
        CacheHealthCheck::class,
    ],
];
```

The response is `200` when the app is healthy or degraded, and `503` when a check reports `unhealthy`. The endpoint is public by default. Set `HEALTH_SECRET`, and callers must send the value in the `X-Health-Secret` header or the `secret` query parameter. Other requests get a `404`.

### Failed Jobs

| Command | Purpose |
|---|---|
| `marko queue:status` | Show queue statistics |
| `marko queue:failed` | List failed jobs |
| `marko queue:retry <id>` | Retry one failed job; `--all` retries every one |

### Caches After a Release

| Cache | Command | When |
|---|---|---|
| Discovery and config | `marko discovery:cache` | Every deploy, and after a change to an environment variable or a config file |
| Compiled templates | `marko view:cache` | Every deploy |
| Page cache | `marko page-cache:clear` | When a release changes what cached pages show |
| Application cache | `marko cache:clear` | When a release changes the data your code caches |

`marko discovery:clear` removes the discovery cache, and the app then discovers everything live on each boot. `marko view:clear` removes the compiled templates.

### Upgrading Marko

All `marko/*` packages share one version number, and each minor release has a page of upgrade notes. Read the pages between your version and the new one before you update, then deploy as usual. See [Upgrading](/docs/guides/upgrading/).

## Checklist

| Check | How |
|---|---|
| Environment is production | `APP_ENV=production`, or no value |
| Base URL is set | `APP_URL` |
| Keys exist | `ENCRYPTION_KEY`, `URL_SIGNING_KEY` |
| Document root | `public/` |
| Proxies are trusted | `ROUTING_TRUSTED_PROXIES` |
| Drivers fit the number of servers | [Choose Drivers](#choose-drivers) |
| Development packages are left out | `composer install --no-dev --optimize-autoloader` |
| Discovery cache is fresh | `marko discovery:cache` on every deploy |
| Migrations are applied | `marko db:migrate` |
| Templates are compiled | `marko view:cache`, and `auto_refresh` is `false` |
| Assets are built | `public/build` holds the Vite manifest |
| Workers run the new code | `marko queue:restart`, and a supervisor restart for the other processes |
| Scheduler runs | Cron entry for `marko schedule:run` |
| Logs go to the right place | `LOG_HANDLERS`, `LOG_LEVEL` |
| Health endpoint answers | `GET /health` |

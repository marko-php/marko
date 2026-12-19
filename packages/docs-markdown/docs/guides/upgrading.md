---
title: Upgrading
description: Move an existing Marko application to a newer release --- requirements, code changes and behavior changes for each version.
---

This page lists what to change in an existing application when you move to a newer Marko release, newest release first. All `marko/*` packages share one version number, so upgrade them together. While Marko is in `0.x`, a new minor version can contain breaking changes.

To skip a release, update straight to the newest one, but work through every section between your version and that one, oldest first. Where two sections name the same setting, the newer one applies.

## From 0.17 to 0.18

0.18 adds features that apps had to write themselves. JSON now holds what you put in it: the rows of collections and loaded relations, and dates as plain strings. The new `#[Hidden]` attribute keeps a property out. The release also finds more mistakes at boot: wrong config values, missing Marko classes, plugin hooks that can never run, and Preferences on interfaces. Many config classes now have properties instead of getters. There is no database migration. Some of the changes give no error, so start with [what your app sends as JSON](#what-your-app-sends-as-json) and the other [changes that give no error](#changes-that-give-no-error).

What is new:

- **Controllers** can receive the [signed-in user](/docs/packages/authentication/#the-current-user-in-controllers), an entity from a route parameter, and a backed enum. They can redirect to a named route, and answer with one message that browsers and JSON clients both understand.
- **Logs** now hold every unexpected exception of a request, without any setup. Old log files are deleted automatically.
- **Disks** can make temporary URLs, read part of a file, and take large uploads straight from the browser, on S3 and on a local disk.
- **The database layer** can save a row only if it still has the values you expect, and increment a column. Queries accept dates and enums as they are.
- **Keys** have commands that generate and rotate them. Waiting jobs and cached values survive a rotation of the encryption key.
- **Templates** can load Vite assets with `vite()`. A form with an expired CSRF token can send the user back with a message and their input.
- **Support staff** can [act as another user](/docs/packages/authentication/#impersonating-a-user) and return to their own account, if your app allows it.
- **Packages** can declare [fallback bindings](/docs/concepts/dependency-injection/#fallbacks), and config can be a [typed class](/docs/packages/config/#typed-config-objects) that is checked at boot. The new [`marko/process`](/docs/packages/process/) runs external commands.
- **Tests** get a database per parallel worker, helpers for CSRF and console commands, and fakes for the cache, locks, the rate limiter, and processes.

| Change | Affects you if |
|---|---|
| [Newer Guzzle, Predis, and RoadRunner packages](#requirements-in-018) | You use `marko/http-guzzle`, `marko/redis`, `marko/queue-redis`, or `marko/roadrunner` |
| [JSON holds more, and dates are strings](#what-your-app-sends-as-json) | Your app sends entities, collections, API resources, dates, or other objects as JSON |
| [Session handlers need `update()`](#session-handlers-write-in-two-methods) | You extend a session handler, hook into its `write()`, or wrote your own |
| [Range requests and streamed writes take another path](#disks-read-ranges-and-write-streams-directly) | A Preference or plugin on a disk changes or audits files |
| [Old log files are deleted](#old-log-files-are-deleted) | You want to keep logs for more than 30 days |
| [Unexpected exceptions are logged](#unexpected-exceptions-are-logged) | Your app already logs them, or you read the worker output of RoadRunner |
| [`.env` values end at a comment](#env-values-end-at-a-comment) | An unquoted value contains a space followed by `#` |
| [Old Vite and Inertia keys are ignored](#old-vite-and-inertia-keys-are-ignored) | You skip 0.17 |
| [Preferences on config getters have no effect](#preferences-that-override-a-config-getter) | A Preference extends a Marko config class, such as `EncryptionConfig` or `SessionConfig` |
| [Date objects in queries are converted](#date-objects-in-queries-are-converted) | You pass Carbon objects to the query builder |
| [The flash template gets lists](#the-flash-template-of-the-admin-panel) | You override the flash template of the admin panel |
| [A Preference on an interface throws](#a-preference-on-an-interface-throws) | A `#[Preference]` names an interface |
| [Config classes have properties](#config-classes-have-properties) | Your code or tests use a Marko config class |
| [Wrong config stops the boot](#wrong-config-stops-the-boot) | Nearly always: the check covers sessions, encryption, security, and more |
| [Plugin hooks that cannot run stop the boot](#plugin-hooks-that-cannot-run-stop-the-boot) | You have plugins |
| [Settings without an effect are removed](#settings-without-an-effect-are-removed) | You read a `driver` setting of the cache, queue, page cache, mail, session, or pub/sub, or parse a status command |
| [`APP_URL` must be a full URL](#app_url-must-be-a-full-url) | `APP_URL` has no `http://` or `https://` |
| [Missing classes stop the boot](#missing-classes-stop-the-boot) | Your code names a class that does not exist in an attribute, a Preference, or a class declaration |
| [Duplicate table names throw](#duplicate-table-names-throw) | Two entities declare the same table |
| [Ended transactions throw](#ended-and-aborted-transactions) | You catch database errors inside a transaction |
| [`vite` is a template function](#template-functions-named-vite) | You registered your own template function with that name |
| [Previous encryption keys are checked](#previous-encryption-keys) | You set `ENCRYPTION_PREVIOUS_KEYS` |
| [Strict session IDs cannot be turned off](#strict-session-ids-cannot-be-turned-off) | Your PHP configuration locks `session.use_strict_mode` |
| [Parallel tests use their own databases](#tests-in-018) | You test with `marko/testing` |
| [Contracts and constructors changed](#custom-implementations-in-018) | You implement a Marko interface, or extend a Marko class |

### Requirements in 0.18

PHP stays at 8.6. Some packages need a newer dependency. Composer updates it for you, unless another package holds it back:

| If you use | It requires |
|---|---|
| [`marko/http-guzzle`](/docs/packages/http-guzzle/) | `guzzlehttp/guzzle` 8.8.1 or later |
| [`marko/redis`](/docs/packages/redis/), [`marko/queue-redis`](/docs/packages/queue-redis/) | `predis/predis` 3.8.1 or later |
| [`marko/roadrunner`](/docs/packages/roadrunner/) | `spiral/roadrunner-http` 4.2.2 or later |

```bash
composer update "marko/*" --with-all-dependencies
```

Composer also installs `marko/errors` with `marko/log`, `marko/process` with `marko/testing`, and `marko/routing` and `marko/config` with `marko/filesystem-local`. An app with `marko/framework` has all but `marko/process` already.

### Before You Deploy 0.18

- **Migrations.** None of Marko's tables change. Still run `marko db:diff` once in development, because it now refuses [duplicate table names](#duplicate-table-names-throw).
- **Discovery cache.** Run `marko discovery:cache` on every deploy, after `composer install --no-dev` and before the new version serves requests. It checks config, plugins, and [missing classes](#missing-classes-stop-the-boot) like a boot does, so a class that comes from a package under `require-dev` shows there and not in a request. Run it with the production environment. If it fails, stop the deploy. A cache built by 0.17 stops the boot. If you do not want a discovery cache, any other `marko` command shows the same errors.
- **Log files.** Set `LOG_MAX_FILES` before the first request if you want to keep files [older than 30 days](#old-log-files-are-deleted).
- **`.env` files.** Check the files on your servers too, for [values that contain a comment sign](#env-values-end-at-a-comment) and for [`APP_URL`](#app_url-must-be-a-full-url).
- **`URL_SIGNING_KEY`.** Look at its value in every `.env` file. If it starts with `#`, the line was copied from an old docs example, and that text was used as the key. 0.18 reads such a line as empty. Set a new key with `marko routing:signing-key --write`, and don't add the old value to `URL_SIGNING_PREVIOUS_KEYS`. Links signed before, such as email verification links already sent, stop working.
- **JSON.** Check [what your app sends](#check-what-your-app-sends) before you deploy.
- **Page cache.** If you use it and cached JSON responses, run `marko page-cache:clear`. Stored pages keep the [old form](#what-your-app-sends-as-json) until they expire.
- **Running processes.** Restart queue workers, `schedule:work`, and every other long-running process. Jobs, sessions, and cached values of 0.17 stay valid.

Then boot the app once in development. It stops on a Preference on an interface, a plugin hook that cannot run, wrong config, and a missing class. The other errors on this page come later, when the code in question runs. Run your static analysis too, if you have it: it finds the removed getters.

### What Your App Sends as JSON

Several changes decide together what is in your JSON. They apply wherever Marko writes JSON for a client or another system: `Response::json()` and arrays returned from an action, Inertia props, server-sent events, broadcasts, webhooks, and the `json` option of the HTTP client. Most of them give no error in your app, so check the result.

| What you send | In 0.18 |
|---|---|
| An entity | Its public properties, without the ones marked `#[Hidden]` |
| A loaded relation or a collection | Its rows. Before, `{}` |
| A paginator | `items`, `meta`, and `links`. Before, `{}` |
| An API resource inside other data | The fields of its `toArray()` |
| A date | A string such as `2026-12-18T09:30:00-05:00` |
| An object whose data JSON cannot show, such as a closure | An exception |

#### Check what your app sends

Do this before you upgrade:

1. **Look at every entity that your app can send**, also as a loaded relation of another one. All its public properties are in the JSON. That includes a password hash, an internal note, and the decrypted value of an `#[Encrypted]` property.
2. **Mark what a client must never see with `#[Hidden]`:**

   ```php
   use Marko\Core\Attributes\Hidden;
   use Marko\Database\Attributes\Column;
   use Marko\Database\Attributes\Table;
   use Marko\Database\Entity\Entity;

   #[Table('accounts')]
   class Account extends Entity
   {
       #[Column]
       public string $name;

       #[Column]
       #[Hidden]
       public string $passwordHash;
   }
   ```

   The property works as before in PHP and in the database. Only JSON leaves it out, also with plain `json_encode()`. The attribute is new in 0.18, so add it in the same change as the upgrade.
3. **Use an [API resource](/docs/packages/api/)** where one client may see a field and another may not.
4. **Compare the output.** Save the JSON of your main endpoints, Inertia pages, and webhooks with 0.17, and compare it with 0.18.

See [Hidden Properties](/docs/packages/database/#hidden-properties).

#### Collections and relations have content

**Before:** an `EntityCollection` was written as `{}`, and its rows were lost:

```json
{"id": 1, "title": "Hello World", "comments": {}}
```

**After:** it is a list of its entities:

```json
{"id": 1, "title": "Hello World", "comments": [{"id": 7, "body": "Nice", "authorEmail": "ann@example.com"}]}
```

A relation that is not loaded is still left out, and encoding never runs a query. This also applies to logs and to your own `json_encode()`.

More classes have content in JSON now. Most of them were `{}` before:

| Class | In JSON |
|---|---|
| `OffsetPaginator`, `CursorPaginator` | `items`, `meta`, and `links`, as in `toArray()` |
| `Cursor` | The cursor string |
| `ResourceCollection` | A list of its items |
| `ValidationErrors` | The messages by field |
| `DirectoryListing` | A list of its entries |
| `MenuItem` (`admin`) | `id`, `label`, `url`, `icon`, `sort_order`, and `permission` |
| `Uri\Rfc3986\Uri`, `Uri\WhatWg\Url` | The URL as a string, with a user name and password if it has them |

**What to do:**

- Remove a loaded relation that the client does not need, or choose the fields with an API resource.
- **Entities that refer to each other now throw.** An example is a post whose loaded comments hold that same post. `Response::json()` throws a `JsonException` with the message `Recursion detected`, and plain `json_encode()` returns `false`. Leave one direction unset, or use an API resource.
- If you extend one of Marko's classes above and added public properties, override `jsonSerialize()` to keep them. A paginator of your own that only implements the interface does not change.

See [Collections in JSON](/docs/packages/database/#collections-in-json).

#### API resources have one form everywhere

A resource inside other response data is written with the fields of its `toArray()`, the same as `toResponse()` gives:

```php
return Response::json(['post' => new PostResource($post)]);
// {"post":{"title":"Hello World","slug":"hello-world"}}
```

**What to do:** change clients, Inertia pages, and webhook receivers that read the fields below a `resource` key, as in `post.resource.title`. They read `post.title` now. The output of `toResponse()` and of a resource nested in another resource does not change. See [Resources in Other Response Data](/docs/packages/api/#resources-in-other-response-data).

#### Dates are strings

**Before:** a date object was written in PHP's internal form.

**After:** it is an RFC 3339 string with its offset, at any depth:

```json
// Before
{"created_at": {"date": "2026-12-18 09:30:00.000000", "timezone_type": 3, "timezone": "America/New_York"}}

// After
{"created_at": "2026-12-18T09:30:00-05:00"}
```

**What to do:**

- Change the clients that read `created_at.date` to read `created_at`. This includes JavaScript, mobile apps, and the receivers of your webhooks. In JavaScript, `new Date(value)` reads the string.
- Update tests that check the old form.
- If a client needs the timezone name or fractions of a second, send them yourself, for example `$date->getTimezone()->getName()`.

Nothing changes for dates that you format yourself, for date classes that implement `JsonSerializable`, such as Carbon, and for JSON that your app stores, such as JSON columns. See [Dates in JSON](/docs/packages/routing/#dates-in-json).

#### Values that cannot be written throw

**Before:** a closure, a generator, an exception, or an object with only private properties was written as `{}`.

**After:** Marko throws an `UnencodableValueException`, a `JsonException`, that names the class and the place: `Closure cannot be written as JSON, at posts`. Plain `json_encode()` does not change.

| Value | What to do |
|---|---|
| A closure | Call it and pass the result |
| A generator or iterator | Pass an array, for example with `iterator_to_array()` |
| Your own class with only private or protected properties | Implement `JsonSerializable`, make the properties public, or pass an array |
| A Marko object such as `UploadedFile`, `Cookie`, `RateLimitResult`, or `HttpResponse` | Pass the values you need from its methods |
| An Inertia prop with a closure inside an array | Make the whole prop the closure: `'user' => fn () => ['posts' => ...]` |
| An object that is meant to be `{}` | Pass `new stdClass()` |

See [Objects That Cannot Be Written](/docs/packages/core/#objects-that-cannot-be-written).

#### Marko's own classes leave out their hashes

Some of Marko's classes use `#[Hidden]` too. If your code reads one of these keys from JSON, read the property in PHP instead:

| Class | Not in JSON |
|---|---|
| `AdminUser` | `password`, `rememberToken` |
| `RememberToken`, `RememberTokenRecord` | `validatorHash` |
| `PasswordResetToken`, `PasswordResetTokenRecord`, `PersonalAccessToken` | `tokenHash` |
| `DatabaseSession` | `id`, `payload` |
| `WebhookPayload` | `secret` |

#### jsonSerialize() needs a return type

`Entity`, `JsonResource`, `EntityCollection`, and the other classes above implement `JsonSerializable` now. If a subclass of yours declares `jsonSerialize()` without a return type, PHP stops with a fatal error when it loads the class. Add one, such as `: mixed` or `: array`.

### Changes That Give No Error

Nothing warns you about the changes in this part, so check them by hand.

#### Session handlers write in two methods

A session that was destroyed while another request was still using it now stays destroyed. Before, the other request stored it again when it finished. To make this work, Marko now writes a session in two ways: `write()` stores a new session, and the new `update()` stores changes to an existing one.

**Before:** a subclass of `FileSessionHandler` or `DatabaseSessionHandler`, or a plugin on one, saw every changed session in `write()`.

**After:** it sees only new sessions there. A handler that encrypts in `write()` stores all later changes without encryption.

**What to do:** do the same work in `update()`:

```php
use Marko\Core\Attributes\Preference;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Session\File\Handler\FileSessionHandler;

#[Preference(replaces: FileSessionHandler::class)]
readonly class EncryptedSessionHandler extends FileSessionHandler
{
    // The constructor takes an EncryptorInterface $encryptor, and read() decrypts

    public function write(
        string $id,
        string $data,
    ): bool {
        return parent::write($id, $this->encryptor->encrypt($data));
    }

    public function update(
        string $id,
        string $data,
    ): bool {
        return parent::update($id, $this->encryptor->encrypt($data));
    }
}
```

In a handler of your own, PHP stops with an error until you add `update()`. Check its `validateId()` as well, because that mistake is silent: it must return `true` only for an ID that the store holds. If it accepts every ID, changes to an unknown session are dropped. See [Custom Session Handlers](/docs/packages/session/#custom-session-handlers).

#### Disks read ranges and write streams directly

This matters when a Preference or plugin on a disk changes file contents, for example to decrypt them, or keeps a record of every access.

**Range requests on S3.** A browser asks for a range when it seeks in a video or resumes a download.

- **Before:** a range of a file sent with `FilesystemFileSource` came from the disk's `readStream()`.
- **After:** it comes from the new `readRange()`, which asks S3 for only those bytes. A Preference or plugin on `readStream()` does not see it, so a disk that decrypts there sends encrypted bytes. Whole files still use `readStream()`.
- **What to do:** override `readRange()` too. The method below reads ranges as 0.17 did. A plugin on `FilesystemInterface` cannot hook `readRange()`. Move it to `S3Filesystem` and hook both methods, or use a Preference.

```php
use Marko\Core\Attributes\Preference;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Routing\File\ResourceChunkReader;

#[Preference(replaces: S3Filesystem::class)]
readonly class DecryptingS3Filesystem extends S3Filesystem
{
    // readStream() decrypts

    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        return new ResourceChunkReader()->read($this->readStream($path), $offset, $length);
    }
}
```

On a local disk, `readRange()` opens the file through `readStream()`, so your code still runs. Do not decrypt in both methods there, or it happens twice. The stream must now be a real file or `php://temp` stream that can seek. With a stream filter or a pipe, a range request throws a `FilesystemException`. Write the contents to `php://temp`, rewind it, and return that.

**Streamed writes on a local disk.**

- **Before:** `LocalFilesystem::writeStream()` read the whole stream and called `write()`.
- **After:** it copies the stream in chunks and does not call `write()`. A Preference or plugin on `write()` alone misses streamed files.
- **What to do:** cover `writeStream()` as well.

#### Old log files are deleted

**Before:** files in `log.path` stayed until you ran `marko log:clear`.

**After:** [`marko/log-file`](/docs/packages/log-file/#automatic-cleanup) deletes the expired files of a channel each time it starts a new file for it. A file expires when it was last written to more than `LOG_MAX_FILES` days ago. The default is 30. A `max_files` in your own `config/log.php`, which only `log:clear` used until now, counts too.

**What to do:** set a higher number, or keep every file:

```bash title=".env"
LOG_MAX_FILES=0
```

`0` has a new meaning for `marko log:clear` as well. Before, it deleted every log file. Now it deletes nothing. To clear old files anyway, run `marko log:clear --days=1`. If you scheduled `log:clear` only to remove old files, you can drop it.

#### Unexpected exceptions are logged

**Before:** an exception that nothing handled showed an error page, but Marko did not log it.

**After:** with [`marko/log`](/docs/packages/log/#unexpected-exceptions) installed, it is logged once, with level error. HTTP exceptions such as a 404 are not. This covers requests, not console commands or queue jobs.

**What to do:** nothing, if your app did not log these exceptions itself. Otherwise check these points:

- **Double records.** A middleware that logs an exception and throws it again, or an error handler of your own that logs, now gives a second record. Remove that logging. In a middleware you can also tell Marko that the exception is already logged: inject `Marko\Core\Error\LoggedExceptions` and call `$this->loggedExceptions->add($exception)` before you throw it again. A middleware that logs and returns a response needs no change.
- **The path is in the log.** The record holds the method, path, and route of the request, never the query string, headers, or body. A path such as `/reset/{token}` contains a secret.
- **RoadRunner.** An exception that is in the log is no longer written to STDERR. If you collect the worker's output, set `LOG_HANDLERS=file,stream`.

To turn it off:

```bash title=".env"
LOG_UNHANDLED_EXCEPTIONS=false
```

#### .env values end at a comment

A comment can now follow a value in a `.env` file. In a value without quotes, everything from a `#` that follows whitespace is a comment.

| Line | Before | After |
|---|---|---|
| `TITLE=Issue #42` | `Issue #42` | `Issue` |
| `BRAND_COLOR= #ff0000` | `#ff0000` | Empty |
| `BRAND_COLOR=#ff0000` | `#ff0000` | `#ff0000` |
| `TITLE="Issue #42"` | `Issue #42` | `Issue #42` |

**What to do:** find these lines, and put the values in quotes:

```bash
grep -nE "^[^#=]+=([^\"'].*)?[[:space:]]#" .env
```

A value in double quotes that contains a double quote followed by a space and `#` is cut too. Put it in single quotes. Variables that the server sets itself are not affected.

#### Old Vite and Inertia keys are ignored

0.17 renamed keys such as `useDevServer` and `assetEntry` to snake_case, and threw an error for the old names. 0.18 ignores an old key, and the default of the new key applies. If you come from 0.16 or earlier, rename them as listed in [Config Keys Are Renamed or Removed](#config-keys-are-renamed-or-removed).

#### Preferences that override a config getter

Many of Marko's config classes now have public properties instead of getters. [Config Classes Have Properties](#config-classes-have-properties) lists them. Marko reads the property, so it no longer calls a getter that your Preference overrides. The value from the config file is used instead. Look for a Preference that takes a secret or a header from another place, such as:

- `EncryptionConfig::key()` from a secret store
- `SecurityConfig::headerContentSecurityPolicy()` built in code
- `SessionConfig::cookieDomain()` chosen per tenant

Without a constructor of its own, such a Preference first stops the boot, because it must repeat the `#[ConfigSection]` attribute. **Adding the attribute makes the app boot, but your getter still has no effect.**

**What to do:** search your modules for classes that extend one of the listed classes. Work out the value in the constructor instead, and leave the attribute out:

```php
// Before
#[Preference(replaces: EncryptionConfig::class)]
readonly class VaultEncryptionConfig extends EncryptionConfig
{
    public function __construct(
        ConfigRepositoryInterface $config,
        private Vault $vault,
    ) {
        parent::__construct($config);
    }

    public function key(): string
    {
        return $this->vault->get('encryption-key');
    }
}

// After
#[Preference(replaces: EncryptionConfig::class)]
readonly class VaultEncryptionConfig extends EncryptionConfig
{
    public function __construct(
        ConfigHydrator $configHydrator,
        Vault $vault,
    ) {
        $config = $configHydrator->hydrate(EncryptionConfig::class);

        parent::__construct(
            key: $vault->get('encryption-key'),
            cipher: $config->cipher,
            previousKeys: $config->previousKeys,
            aadFallback: $config->aadFallback,
        );
    }
}
```

- **The "before" class above still boots.** It throws a `TypeError` only when the object is first built, because the parent constructor takes the values now.
- **A Preference that overrides no getter** only needs the attribute, for example `#[ConfigSection('session')]`.
- **The object is built once and shared.** If your app changes or swaps the config repository while it runs, for example per tenant, these classes keep the first values. Decide such a value in the class that uses it.

See [Replacing a Section Class](/docs/packages/config/#replacing-a-section-class).

#### Date objects in queries are converted

The query builder now accepts any date object and converts it to `database.timezone`, as saving an entity does.

**Before:** most date objects threw an error. One with a `__toString()` method, such as Carbon, was sent as its own text, in its own timezone.

**After:** Carbon objects are converted too. The value changes when the object's timezone is not `database.timezone`.

**What to do:** nothing, if you mean a moment in time. To send a clock time as it is, pass a string: `$date->format('Y-m-d H:i:s')`.

#### The flash template of the admin panel

The admin panel now shows flash messages correctly, also on the dashboard. The dashboard passes a list of messages for each type.

**What to do:** if your app overrides `admin-panel::partials/flash`, loop over the types and their messages. A template that prints `flashMessages.success` as text does not show them. Your own admin pages must pass `flashMessages` themselves. See [Flash Messages](/docs/packages/admin-panel/#flash-messages).

### A Preference on an Interface Throws

Bind interfaces, and use Preferences for classes. A `#[Preference]` that names an interface worked by accident. Now the boot and `marko discovery:cache` stop with a `PreferenceConflictException`, which shows the line to write instead.

```php
// Before
#[Preference(replaces: PaymentInterface::class)]
class MyPayment implements PaymentInterface {}
```

```php title="module.php"
// After, without the attribute on the class
return [
    'bindings' => [
        PaymentInterface::class => MyPayment::class,
    ],
];
```

**In a package in `vendor/`**, a binding does not work when another package already binds the interface, because both have the same priority. Use one of these:

- Put the Preference on the class that the other package binds, for example `#[Preference(replaces: StripePayment::class)]`. This does not work when that package binds a closure that builds the object itself.
- Call `$container->bind()` in a `boot` callback, and load after the other package.
- If the other package is yours and its binding is only a backup, move it to `fallbacks`. Any binding then replaces it.

See [Overriding Another Module's Bindings](/docs/concepts/dependency-injection/#overriding-another-modules-bindings).

### Config Classes Have Properties

One rule decides which config classes changed. A class that only holds the settings of its own section has public properties now. A class that has to work something out, such as a lookup by name, keeps its methods. So `MailConfig`, `CacheConfig`, `LogConfig`, `QueueConfig`, and others keep their methods, except for [`driver()`](#settings-without-an-effect-are-removed).

| Package | Class | Getters that are properties now |
|---|---|---|
| `amphp` | `AmphpConfig` | `shutdownTimeout`, `channels` |
| `authentication-token` | `TokenConfig` | `expirationDays` |
| `cache-redis` | `RedisCacheConfig` | `connection`, `prefix` |
| `cors` | `CorsConfig` | `paths`, `allowedOrigins`, `allowedMethods`, `allowedHeaders`, `exposeHeaders`, `supportsCredentials`, `maxAge` |
| `encryption` | `EncryptionConfig` | `key`, `cipher`, `previousKeys`, `aadFallback` |
| `forms` | `FormsConfig` | `neverFlash`, `fallbackRedirect` |
| `media` | `MediaConfig` | `disk`, `maxFileSize`, `allowedMimeTypes`, `allowedExtensions`, `mimeExtensionMap` |
| `media-imagick` | `ImagickConfig` | `allowedRasterFormats`, `maxWidth`, `maxHeight`, `maxPixels`, `maxFrames`, `memoryBytes`, `mapBytes`, `diskBytes`, `timeSeconds` |
| `notification-database` | `NotificationDatabaseConfig` | `claimRetentionDays` |
| `pagination` | `PaginationConfig` | `perPage`, `maxPerPage`. `clampPerPage()` stays a method |
| `pubsub` | `PubSubConfig` | `prefix`. `driver()` [is removed](#settings-without-an-effect-are-removed) |
| `queue-redis` | `RedisQueueConfig` | `connection`, `prefix`, `blockFor` |
| `ratelimiter` | `RateLimiterConfig` | `defaultMaxAttempts`, `defaultDecay`, `ipv6Prefix` |
| `search` | `SearchConfig` | `maxPerPage`, `maxOffset`. `clampPerPage()` stays a method |
| `security` | `SecurityConfig` | `csrfSessionKey`, `headerXContentTypeOptions`, `headerXFrameOptions`, `headerXXssProtection`, `headerStrictTransportSecurity`, `headerReferrerPolicy`, `headerContentSecurityPolicy` |
| `session` | `SessionConfig` | `lifetime`, `expireOnClose`, `path`, `cookieName`, `cookiePath`, `cookieDomain`, `cookieSecure`, `cookieHttpOnly`, `cookieSameSite`, `gcProbability`, `gcDivisor`. `driver()` [is removed](#settings-without-an-effect-are-removed) |
| `translation` | `TranslationConfig` | None. It had properties already, and only its constructor changes |
| `view-latte` | `LatteViewConfig` | `strictTypes` |
| `view-twig` | `TwigViewConfig` | `cacheDirectory`, `extension`, `autoRefresh`, `strictVariables`, `autoescape`, `debug`, `charset` |
| `webhook` | `WebhookConfig` | None. It had properties already, and only its constructor changes |

**What to do:** drop the parentheses. The names and types are the same:

```php
// Before
$seconds = Durations::toSeconds($sessionConfig->lifetime());

// After
$seconds = Durations::toSeconds($sessionConfig->lifetime);
```

A call to a removed getter throws an `Error` only when the line runs. To find the files to check:

```bash
grep -rlE "\b(Amphp|Token|RedisCache|Cors|Encryption|Forms|Media|Imagick|NotificationDatabase|Pagination|PubSub|RedisQueue|RateLimiter|Search|Security|Session|Translation|LatteView|TwigView|Webhook)Config\b" app modules tests
```

**The constructors take the values** instead of the config repository. Code that injects one of these classes needs no change. Where you build one with `new`, pass the values:

```php
// Before
new PaginationConfig($configRepository);

// After
new PaginationConfig(perPage: 15, maxPerPage: 100);
```

A [Preference on one of these classes](#preferences-that-override-a-config-getter) needs a check by hand. A plugin on a removed getter [stops the boot](#plugin-hooks-that-cannot-run-stop-the-boot).

### Wrong Config Stops the Boot

**Before:** a wrong value threw when something first read it. A setting that your app never used could hold anything.

**After:** every setting of the classes in the [table above](#config-classes-have-properties) is checked at each boot that does not use the discovery cache, when its package is installed. `marko discovery:cache` checks them too. This affects nearly every app, because `marko/session`, `marko/security`, and `marko/encryption` are on the list, and the cache and queue packages need `marko/encryption`.

These can stop an app that ran on 0.17:

| Setting | Value that stops the boot | What to do |
|---|---|---|
| Any variable that a config file reads with `Env`, also in other sections | One that cannot be read, such as `CACHE_TTL=abc` | Fix or remove the variable |
| The lists in `cors`, `amphp.channels`, `encryption.previous_keys`, `forms.never_flash`, `media.allowed_mime_types`, `media.allowed_extensions`, `media-imagick.allowed_raster_formats` | A list with keys or gaps, such as the result of `array_filter()` | Wrap it in `array_values()` |
| Every other setting in the checked sections, also one you do not use | `null` or a wrong type | Use the type of the shipped config file |
| `session.lifetime`, `ratelimiter.default_decay_seconds`, `queue-redis.block_for` | A negative number | Use 0 or more |
| `pagination.max_per_page`, `search.max_per_page` | Below 1 | Use 1 or more |
| `authentication-token.token_expiration_days`, `notification-database.claim_retention_days` | Below 1 | Use 1 or more, or `null` |
| `ratelimiter.ipv6_prefix` | Outside 1 to 128 | Use a number in that range |
| `forms.fallback_redirect` | Not a path on your site | Start it with one `/` |
| `forms.never_flash` | A blank entry | Remove it |
| `webhook.timeout`, `webhook.timestamp_tolerance`, `webhook.max_body_bytes`, `webhook.max_response_bytes` | 0 or less | Use 1 or more |
| `webhook.max_retries`, `webhook.retry_delay` | A negative number | Use 0 or more |

The message names the key. An empty `ENCRYPTION_KEY` does not stop the boot. It throws where the key is used, as before.

Some values now throw another exception. A negative webhook time or `queue-redis.block_for` throws `Marko\Core\Exceptions\InvalidDurationException`. An entry of `encryption.previous_keys` or `forms.never_flash` that cannot be a string, such as an array, throws a `ConfigException`.

### Plugin Hooks That Cannot Run Stop the Boot

**Before:** a `#[Before]` or `#[After]` hook on a method that the target does not have was skipped without an error.

**After:** the boot and `marko discovery:cache` stop with a `PluginException`. It names the plugin and the hook. When the target has a method with a similar name, it asks whether you meant that one. Otherwise it says what to do when the method was removed or only exists in a subclass.

**What to do:** the hook did nothing in most cases, so decide what it was meant to do:

| Cause | Fix |
|---|---|
| The plugin method is called `beforeSave()`, and the attribute names no method | Write `#[Before(method: 'save')]`, or rename the method to `save()` |
| The name differs only in upper and lower case | Write it exactly as the target does |
| The method is gone or is a property now, like the [config getters](#config-classes-have-properties) | Delete the hook, and use a Preference to change the value |
| Only a subclass, an implementation, or a Preference has the method | Make that class the target. Such a hook did run in some cases |
| The method is protected, private, static, or the constructor | Hook a public method, or use a Preference |

### Settings Without an Effect Are Removed

Nothing in Marko used these settings to decide anything, so your app works as before. A leftover value in your config or `.env` is ignored.

| Setting | Environment variable | Removed getter |
|---|---|---|
| `cache.driver` | `CACHE_DRIVER` | `CacheConfig::driver()` |
| `queue.driver` | None | `QueueConfig::driver()` |
| `page-cache.driver` | `PAGE_CACHE_DRIVER` | `PageCacheConfig::driver()` |
| `mail.driver` | None | `MailConfig::driver()` |
| `session.driver` | None | `SessionConfig::driver()` |
| `pubsub.driver` | `PUBSUB_DRIVER` | `PubSubConfig::driver()` |
| `notification.channels` | None | The class `NotificationConfig` |

**Drivers.** The installed driver package is what runs, for example `marko/cache-redis`. To change a driver, install the other package and remove the current one. `database.driver`, `queue.restart_signal_driver`, and the `driver` of a guard or a disk do choose something, and stay.

**Notification channels.** Each notification names its channels in its own `channels()` method.

**What to do:**

- Delete the settings from your config files and `.env`, and the file `config/notification.php`.
- If your code calls one of the getters, use `Marko\Core\Module\DriverInspector` to find the driver that runs, or move the value to your own config.
- `marko/notification` no longer installs `marko/config`. If your app uses it, require it directly.

**The status commands show the real driver.** `cache:status`, `queue:status`, and `page-cache:status` used to print the setting. They now print the package and class that run:

```text
Cache Driver: marko/cache-file (Marko\Cache\File\Driver\FileCacheDriver)
```

`cache:status` prints the path only for the file driver. Without an installed driver, `cache:status` and `page-cache:status` exit with 1 instead of 0. Adjust scripts that read this output or the exit code.

### APP_URL Must Be a Full URL

**Before:** with `APP_URL=example.com`, absolute links were built without a scheme, and did not work.

**After:** building an absolute URL, or signing a relative one, throws an `InvalidBaseUrlException`. This happens when the link is built, so it can first show up in a queued mail. An empty `APP_URL` keeps its own errors, and relative URLs are not affected.

**What to do:** start `APP_URL`, or `routing.url` in your config, with `http://` or `https://` and a host. A port and a path are allowed, a query or a fragment is not:

```bash title=".env"
APP_URL=https://example.com
```

Code that catches `UrlSigningException` for a malformed base URL must catch `InvalidBaseUrlException`.

### Missing Classes Stop the Boot

Code that names a class that does not exist used to be ignored in several places. It is an error now. The boot and `marko discovery:cache` stop, in production too, and the message names the class, the place, and the fix. Until you fix it, no `marko` command runs, because each one boots the app.

Marko checks every class that it loads from a module while it looks for controllers, observers, plugins, commands, and so on. This includes installed packages:

| What is missing | Example | Exception |
|---|---|---|
| The class of a Marko attribute, anywhere in a class | `#[Cacheable]` without `marko/page-cache`, or a misspelled name | `ModuleException` |
| The `use` line of a Marko attribute | `#[Observer]` without its import | `ModuleException`, with the line to add |
| A Marko parent class, interface, or trait | A class that implements an interface of a package that is not installed | `ModuleException` |
| A class in the argument of an attribute on a controller. Only a constant, an enum case, or `new` counts | `#[Get('/reports', name: RouteNames::REPORTS)]` without the class `RouteNames` | `RouteException` |
| Any attribute class on a controller, its methods, and the parameters of its actions | A missing `use` line for your own attribute | `RouteException` |
| A method attribute in the namespace of one of your modules, also on a class without another route | Your own route attribute with a typo in its name | `RouteException` |
| The class that a Preference replaces | `#[Preference(replaces: OldMailer::class)]` after `OldMailer` was removed | `PreferenceConflictException` |
| A Marko attribute on a migration, or its `use` line. It is checked when the migration runs or is rolled back, not at boot | `#[WithoutTransaction]` without its import | `ModuleException`, before the migration changes anything |
| A class that a `#[Component]` names | A parent class or argument from a package that is not installed | `LayoutException` |

Outside controllers, a missing attribute from elsewhere is still ignored, such as one for your IDE. The namespace decides: if a module uses `Acme\Blog\` and an optional package has the attribute `Acme\Blog\Extra\Feature`, that attribute on a method counts as the module's own. Without the package, it stops the boot too.

A Preference whose `replaces` is a string with a leading backslash now works. Before, it had no effect.

**What to do:**

1. Run any `marko` command in development. If it stops, do what the message says: install the package, fix the name, add the `use` line, or remove the attribute.
2. If the package is under `require-dev` and production code uses it, move it to `require`. Otherwise the app boots in development and stops in production.
3. Run `marko discovery:cache` in the deploy, [as described above](#before-you-deploy-018).
4. If a migration stops, add the `use` line from the message and run `marko db:migrate` again. Earlier migrations of the same run stay applied.

If you link Marko packages from another checkout with a Composer path repository, `vendor/bin/marko` now loads only the packages of your project. A package that your project does not require may show up as missing on the command line for the first time. Require it.

**Optional packages in your own modules.** A class file is skipped in one case only: it needs a Marko parent class, interface, or trait from a package that is not installed, or replaces a class of it with a Preference, and its module lists that package under `suggest`:

```json title="composer.json"
"suggest": {
    "marko/view": "Adds the template functions"
}
```

There is no such exception for attributes. If a module that you publish uses the attributes of a package, move the package to `require`. See [Skipped Files](/docs/packages/core/#skipped-files) and [Missing Attribute Classes](/docs/packages/core/#missing-attribute-classes).

### Duplicate Table Names Throw

**Before:** when two entities declared the same table, the one registered last replaced the other without an error.

**After:** `db:diff` and `db:migrate` throw an `EntityException` that names the table and both classes. This includes an entity of yours that extends an entity of a package and repeats its table name, and an own `notification_claims` or `remember_tokens` table next to Marko's.

**What to do:** to add columns to a package's table, [extend it](/docs/packages/database/#table-extension):

```php
// Before
#[Table('blog_posts')]
class ShopPost extends Post {}

// After
#[Table(extends: Post::class)]
class ShopPost extends Entity {}
```

The new columns are then a companion of the post: read them with `$post->companion(ShopPost::class)`. For two different tables, rename one. Write a migration that renames the table in the database before you run `db:migrate`.

### Ended and Aborted Transactions

A database can end or abort a transaction while your code is still inside it. The next statement now throws a `Marko\Database\Exceptions\TransactionException`.

| Database | What ends or aborts the transaction | Before | Now |
|---|---|---|---|
| MySQL, MariaDB | A deadlock that your code catches inside the transaction | Later statements were stored outside the transaction. A `commit()` right after the deadlock looked successful | The next statement or `commit()` throws, and nothing is stored |
| MySQL, MariaDB | `CREATE`, `ALTER`, `DROP`, or `TRUNCATE`, which commit what came before | Later statements were stored outside the transaction, and `commit()` threw | The next statement or `commit()` throws |
| SQLite | A failed `INSERT OR ROLLBACK` | The same | The same |
| MySQL, MariaDB, SQLite | `COMMIT` or `ROLLBACK` sent through `execute()` | The same | The same |
| PostgreSQL | A failed statement, followed by a nested transaction | The nested `transaction()` threw a `QueryException` | It throws a `TransactionException` |

**What to do:**

- Let a `DeadlockException` leave the `transaction()` callback, and pass `attempts` to run it again.
- Move schema changes out of transactions on MySQL and MariaDB.
- Open and close transactions with Marko's methods, not with SQL.
- Where you catch `QueryException` around a commit or a nested transaction for these cases, catch `TransactionException`. It does not extend `QueryException`.

See [When the Database Ends the Transaction](/docs/packages/database/#when-the-database-ends-the-transaction).

### Template Functions Named vite

`marko/vite` now registers the template functions `vite`, `vite_asset`, and `vite_preload`. If your app registers one of these names with `#[TemplateFunctions]`, rendering a template throws a `ViewProviderException` that names both classes.

**What to do:** remove your function and use [the one from `marko/vite`](/docs/packages/vite/#in-templates), or rename yours. To keep your own version under the same name, replace `Marko\Vite\View\ViteFunctionProvider` with a Preference.

### Previous Encryption Keys

The cache and the queue now also accept values that were signed with a key in `ENCRYPTION_PREVIOUS_KEYS`. Waiting jobs, failed jobs, and cached values stay valid when you [rotate `ENCRYPTION_KEY`](/docs/packages/encryption/#rotating-the-key).

- **Every entry must be valid.** Each must be base64 of at least 16 bytes. Before, the cache and the queue did not read this setting. Now a malformed entry makes them throw a `TamperedCacheValueException` or a `SerializationException`. List only keys such as the ones `marko encryption:key` generates, or leave the setting empty.
- **RabbitMQ workers check the keys first.** `RabbitmqQueue::pop()` throws for an empty or malformed key on every call, also when the queue is empty. Before, it threw only when a message was waiting.

### Strict Session IDs Cannot Be Turned Off

If `php_admin_value` sets `session.use_strict_mode` to off, starting a session now throws a `SessionException`. Before, the session started without strict mode. Remove that line from the PHP configuration.

### Tests in 0.18

**Parallel runs use their own databases.** With `pest --parallel`, `TestDatabase` gives each worker a database named `<database>_test_<token>`, creates it, and migrates it. Before, all workers shared the one from `config/database.php`.

- Set `APP_ENV=testing` in `phpunit.xml`. In any other environment, a parallel run throws:

  ```xml title="phpunit.xml"
  <php>
      <env name="APP_ENV" value="testing" force="true"/>
  </php>
  ```

- Allow the test database user to create databases, or create them by hand.
- If your `config/database.php` adds `TEST_TOKEN` to the name, remove that.

See [Parallel Runs](/docs/packages/testing/#parallel-runs).

**`actingAs()` ends with the test.** On a shared application, the user stayed signed in for the next tests. Call it in each test or in `beforeEach()`, not in `beforeAll()`.

**Assertions of the fakes count.** A test that only checks a fake is no longer risky. Remove `->throwsNoExceptions()` and `expectNotToPerformAssertions()` from such tests, or PHPUnit reports them as risky now.

**Values that tests must provide:**

- A [config class with properties](#config-classes-have-properties) takes its values in the constructor, not a `FakeConfigRepository`. This includes the `EncryptionConfig` of a `CacheValueSigner` or `JobEnvelope` that you build by hand.
- A fake config for a whole application needs every key of these classes for the installed packages. Set it before a class is first used, because the object does not change afterwards.
- A container that you build without `Application` needs a binding for `UuidGeneratorInterface` to resolve a database, Redis, or RabbitMQ queue.

### Custom Implementations in 0.18

If you implement one of these interfaces, add the method. PHP stops with a fatal error when it loads a class without it.

| Contract | Change |
|---|---|
| `SessionHandlerInterface` | New `update(string $id, string $data): bool`. Replace the data of a session that exists, in one atomic step, and return `true`. If it is gone, store nothing and return `false` |
| `SessionInterface` | `save()` returns `bool`. `false` means that changes were dropped, because the session no longer exists. This also applies to subclasses of `Session` and `FakeSession` |
| `FilesystemManagerInterface` | New `capability(string $capability, ?string $disk = null): object`. Return the disk when it is an instance of `$capability`, otherwise throw `UnsupportedFilesystemFeatureException::capability()` |
| `RotationStrategyInterface` (`log-file`) | New `ownsFile(string $filePath, string $channel): bool`. Return `true` only for names that `getCurrentPath()` gives for that channel, because expired files it accepts are deleted |
| `RepositoryInterface` | New `saveIf(Entity $entity, array $expected): bool` |
| `QueryBuilderInterface`, `EntityQueryBuilderInterface` | New `increment(string $column, int\|float $amount = 1): int` and `updateReturning(array $data, array $columns): array`. `update()` can receive `Sql` values |

- **Repositories.** A class that extends `Repository` already has `saveIf()` and `findOneByOrFail(array $criteria): Entity`. If yours has a method with one of these names, its signature must match. `saveIf()` does not call `save()`, so repeat there what an overridden `save()` checks or changes.
- **Query builders.** Extending `SqlQueryBuilder` gives you the new methods. A builder that implements the interface on its own must also convert values, because the database queue and the password reset tokens now pass date objects. Use `DatabaseTimezoneConfig::format()` for a `DateTimeInterface` and `->value` for a `BackedEnum`.
- **Broadcasters and HTTP clients.** If your own driver encodes JSON, use `Marko\Core\Support\JsonEncoder::encode()` instead of `json_encode()`, so that it follows the [same rules](#what-your-app-sends-as-json) as Marko's drivers.
- **Rotation strategies.** A subclass of `DailyRotation` or `SizeRotation` that changes the file name must override `ownsFile()`.
- **Log config.** A negative `log.max_files` throws an `InvalidLogConfigException`.
- **Database drivers.** Bind `DatabaseCreatorInterface` for parallel tests. Extend `AbstractDatabaseCreator`.
- **Entity lookups.** `EntityNotFoundException::$id` can be `null`, when `findOneByOrFail()` finds nothing.

**Changed constructors.** These matter only if you replace the class with your own constructor, or build it with `new`:

| Class | Constructor now |
|---|---|
| `MySqlQueryBuilder`, `PgSqlQueryBuilder`, `SqliteQueryBuilder` | An optional `?DatabaseTimezoneConfig $databaseTimezoneConfig` is last. A Preference with its own constructor must accept it and pass it to the parent, or the container throws |
| `DashboardController` (`admin-panel`) | A `SessionInterface $session` is last |
| `ErrorReport` (`errors`) | A required `?RequestContext $request` is last. `ErrorReport::fromThrowable()` needs no change |
| `ClassFileParser` (`core`) | An optional `AttributeClassChecker`, instead of the `AppEnvironment` |
| `StatusCommand` (`cache`, `queue`, `page-cache`) | A `DriverInspector` is last. The cache and page cache ones also take the cache |
| The 20 [config classes](#config-classes-have-properties) | One parameter for each setting, instead of the config repository |

**Removed:** `NotificationConfig`, `DiscoverySkip::message()`, `RedisQueueException`, `EncryptionException::invalidPreviousKeys()`, `ViteConfigurationException::renamedKeys()`, and `InertiaConfigurationException::renamedKey()`.

## From 0.16 to 0.17

0.17 requires PHP 8.6 and uses its new types in the public API. It also turns many silent mistakes into errors, and makes Preferences, plugins and templates work that were ignored before.

| Change | Affects you if |
|---|---|
| [PHP 8.6 is required](#requirements) | Always |
| [Module setup mistakes stop the boot](#module-setup-mistakes-stop-the-boot) | An `app/` folder is not registered as a module, or a `module.php` has a misspelled key |
| [Preferences and plugins take effect](#preferences-and-plugins-take-effect) | You have a Preference or plugin on a Marko class |
| [`save()` and `delete()` throw](#saving-and-deleting-entities) instead of writing to the wrong row or to none | You change a primary key, set one by hand, save rows that others delete, or save again after a rollback |
| [App templates win](#app-templates-win) | A template in `app/` or `modules/` has the same name as a package's template |
| [Invalid validation rules throw](#invalid-validation-rules-throw) | You use `marko/validation` |
| [Config keys are renamed or removed](#config-keys-are-renamed-or-removed) | You ship your own config for vite, inertia, the rate limiter, the debugbar, authentication, queue or mail |
| [Jobs take services in `handle()`](#jobs-take-services-in-handle) | A job uses `ContainerAwareJobInterface` or `#[\Override]` |
| [One rule decides who gets JSON](#one-rule-decides-who-gets-json) | Clients send JSON without an `Accept` header |
| [Trusted proxies have one setting](#trusted-proxies-have-one-setting) | Your app runs behind a proxy or load balancer |
| [`user()` throws outside a request](#user-throws-outside-a-request) | A job, command or boot callback asks for the current user |
| [Controllers, routes and forms](#controllers-routes-and-forms) | You extend a routing attribute, accept uploads, or use `old` input in a template |
| [Time values are `Time\Duration`](#time-values-are-durations) | You set cache ttls, queue delays, rate limits, cookie ages, locks or timeouts in code |
| [Sort directions are `SortDirection`](#sort-directions-are-an-enum) | You pass a direction to `orderBy()`, `orderByRaw()`, `sortBy()` or `withSort()` |
| [`#[Cacheable(ttl:)]` is renamed](#cacheable-takes-ttlseconds) | You use `marko/page-cache` |
| [Column types, queries, transactions and migrations](#database-and-entities) | You use `marko/database` |
| [Login, sessions and the admin area](#login-sessions-and-the-admin-area) | You use `marko/authentication`, `marko/authorization`, `marko/session` or the admin packages |
| [Mail and notifications](#mail-and-notifications) | You send mail or notifications |
| [Queues, webhooks and scheduled tasks](#queues-webhooks-and-scheduled-tasks) | You use RabbitMQ, webhooks or cron expressions |
| [Failed file operations throw](#failed-file-operations-throw) | You check the return value of local filesystem calls |
| [S3 and media](#s3-and-media) | You call `info()` on S3, or use `marko/media` |
| [Malformed URLs are refused](#malformed-urls-are-refused) | You sign URLs, send webhooks, use passkeys, or have raw special characters in route paths |
| [Vite and Inertia](#vite-and-inertia) | You use `marko/vite` or `marko/inertia` |
| [Cache, Redis and pub/sub](#cache-redis-and-pubsub) | You use the array cache, or catch connection errors |
| [Development tools](#development-tools) | You use `marko up`, `devai` or the MCP server |
| [Contracts and constructors changed](#custom-implementations) | You implement a Marko interface, extend a Marko class or build one with `new` |

### Requirements

- **PHP 8.6.0 or later.** PHP 8.5 is no longer supported. Upgrade the CLI, the web server's PHP and your CI.
- **`ext-imagick` built from source**, if you use [`marko/media-imagick`](/docs/packages/media-imagick/). No tagged imagick release supports PHP 8.6 yet, so `pecl install imagick` fails. Build it from the upstream `master` branch, or switch to [`marko/media-gd`](/docs/packages/media-gd/).
- **Guzzle 8**, if you use [`marko/http-guzzle`](/docs/packages/http-guzzle/). Composer cannot install 0.17 while another package holds Guzzle at version 7. Run `composer why guzzlehttp/guzzle` to find it.
- **Predis 3**, if you use [`marko/redis`](/docs/packages/redis/) or [`marko/queue-redis`](/docs/packages/queue-redis/). 0.16.1 already requires it, so this is new only if you come from 0.16.0. It matters only for code that calls the Predis client directly.

### Before You Deploy

**Boot the app once in development.** Most setup problems on this page stop the boot with a message that names the file and the fix.

**Discovery cache.** If you use the [discovery cache](/docs/packages/core/#discovery-cache), run `marko discovery:cache` as part of the deploy. A cache built by the old release is stale, and a stale cache stops the boot.

**Migrations.** Run `marko db:migrate` in development, review the generated migration and commit it. In production, run `marko db:migrate` before the new code takes requests. These tables change:

| Package or entity | Change |
|---|---|
| `marko/authentication-database` | A new `remember_tokens` table, unless `marko/admin-auth` already created it |
| `marko/admin-auth` | A new `password_reset_tokens` table, unless you already use `marko/authentication-database` |
| `marko/notification-database` | An index on `notifications`, and a new `notification_claims` table. An app's own table of that name [collides](#mail-and-notifications) |
| `marko/webhook` | `webhook_attempts.webhook_url` becomes `TEXT` |
| `marko/media` | The default of `media_attachments.attachable_id` becomes the string `'0'` |
| Your own entities | Date and integer enum columns without a `type:`. See [Column types](#column-types) |

Without the first two tables, remember-me logins, returning remembered users and password resets fail with a `QueryException`. See [Remember-me and reset tokens](#login-sessions-and-the-admin-area).

On PostgreSQL, `db:diff` and `db:migrate` now look for tables along the connection's `search_path`, not only in `public`. PostgreSQL's default path starts with a schema named after the database role. If your database has such a schema, its tables now come before the ones in `public`. Run `marko db:diff` first and check that it reports what you expect. See [Schema](/docs/packages/database-pgsql/#schema).

`db:migrate` and `db:seed` also run files in [`src/Data` and `src/Seed`](#seeders-and-data-migrations) that they ignored before. Check those folders first.

**Queues.** Let the queues drain before you deploy, then restart the workers. Jobs queued by 0.16 still run, with these exceptions:

- A queued `TwoFactorLockedOutEvent` fails when an async observer reads its lockout time.
- A queued notification that fails is retried on every channel, not only on the failed one.
- A job class that no longer has its `$container` property raises a PHP deprecation notice for each old payload. If you cannot drain the queue, add `#[AllowDynamicProperties]` to the class until the old jobs have run.

**RabbitMQ delay queues.** Delayed jobs now wait in `{queue}_delay_{milliseconds}` queues, which the driver creates and the broker removes. A broker user with restricted `configure` permissions needs a pattern that allows `{queue}_delay_.*` and `failed_jobs`. Jobs in an old `{queue}_delay` queue still run. Delete that queue once it is empty.

**Environment name.** `marko/roadrunner` and `marko/vite` now read `MARKO_ENV` first, then `APP_ENV`, like the rest of the framework. `local`, `dev` and `development` all mean development, and an unset name means production.

- On a RoadRunner server that others can reach, set the name to `production`. With `local` or `dev`, its error pages now show the exception and its trace.
- For local work with Vite, set `APP_ENV=local`. Before, an unset name also used the dev server.

**Proxies and HSTS.** Behind a proxy that ends TLS, set [`routing.trusted_proxies`](#trusted-proxies-have-one-setting), or have the web server set `HTTPS=on`. Without either, the app no longer sends `Strict-Transport-Security`.

**Session lifetime.** The session cookie of an active user is now renewed. Before, every user was signed out once `session.lifetime` had passed since the cookie was first sent. Now that happens only to a user who stays away. Check that the value still fits your app.

**Mail sender.** Set `MAIL_FROM_ADDRESS`. The shipped `hello@example.com` is gone, and a message without any sender throws.

**Health checks.** Checks that you register now run, and `/health` answers `503` when one fails. Make sure they pass in production, or a load balancer can take the app out of service.

**Scripts that run PHP.** A script that ends with an uncaught exception now exits with status 255 instead of 0. A cron job, deploy step or CI step whose failure went unnoticed now stops.

**Long-running processes.** Restart queue workers, `schedule:work`, `pubsub:listen` and the SSE server, so that they run the new code on PHP 8.6. From 0.17, `pubsub:listen` finishes its current message before it stops, which can take up to `amphp.shutdown_timeout` seconds (30 by default). Give your process manager at least that long. The command exits with 1 when the subscription ends without a stop signal.

**Open-file limit.** If you run the [`marko/broadcasting-amphp`](/docs/packages/broadcasting-amphp/) server, check `ulimit -n`. PHP 8.6 lifts the old cap of about 1,000 connections, so the process open-file limit is now the ceiling. The server warns at startup when `max_connections` is too high for it. See [Open-File Limit](/docs/packages/broadcasting-amphp/#open-file-limit).

### Update the Packages

Raise the PHP constraint in your `composer.json` to `^8.6.0`, along with any `marko/*` constraint that pins an older version. If you set `config.platform.php`, raise that too. Then update on PHP 8.6:

```bash
composer update "marko/*" --with-all-dependencies
```

Run your static analysis next, if you have it. PHPStan reports most of the type changes below. After that, run your tests.

`marko/security` no longer installs `marko/encryption`, because CSRF tokens are not encrypted any more. If your own code uses `marko/encryption`, require it directly. You can remove an encryption driver that you installed only for CSRF. Keep it for `#[Encrypted]` columns and queued webhooks, and keep `ENCRYPTION_KEY` for `marko/cache-file`, `marko/cache-redis` and `marko/queue`.

### What Stays the Same

- **Time settings** in config files and environment variables keep their names, units and integer values. `cache.default_ttl` is still seconds and `session.lifetime` is still minutes.
- **Stored data** still loads: cache entries, locks, sessions, remember-me tokens, broadcasting tokens, failed jobs, cached pages and password hashes. The exceptions are some [queued jobs](#before-you-deploy), and the [password reset links](#login-sessions-and-the-admin-area) of an admin app.
- **A job's own `$timeout` and `$backoff` properties** are still integer seconds. Do not change them to a `Duration`.
- **CLI options** such as `queue:work --sleep=5` are still whole seconds.
- **`#[RateLimit(decaySeconds: 60)]`** is unchanged, because an attribute argument cannot be a `Duration`.

### Module Setup Mistakes Stop the Boot

These mistakes were ignored. They now throw a `ModuleException` that names the file:

| Mistake | What to do |
|---|---|
| An unknown key in `module.php`, or a value without a key | Fix the spelling or remove the entry. Valid keys are `enabled`, `sequence`, `bindings`, `singletons`, `boot`, `globalMiddleware`, `discovery`, `shutdown` and `arguments` |
| A `preferences` key in `module.php` | Move interfaces to `bindings`. To replace a class, put `#[Preference]` on the replacement |
| A folder in `app/` with a `src/` directory or a `module.php`, but no module flag | Add the flag below. If it is not a module, set the flag to `false` or move the folder out of `app/` |
| Invalid JSON in a `composer.json` under `app/` or `modules/` | Fix the JSON. The usual cause is a single backslash in a namespace: write `"App\\Blog\\"` |
| A `composer.json` there that holds a JSON list, such as `[]` | Write a JSON object |

```json title="app/blog/composer.json"
{
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

### Preferences and Plugins Take Effect

Many Preferences and plugins were ignored without an error. They now work. Search your code for `#[Preference` and `#[Plugin`, and remove the ones you do not want.

**These Preferences now apply everywhere:**

- A Preference on a class that is bound to an interface. With `PriceInterface` bound to `BasePrice` and a Preference on `BasePrice`, code that injects `PriceInterface` now gets the replacement.
- A Preference in `app/` for a class that a package replaces too. With a discovery cache, the package's Preference could win.
- A Preference or plugin whose attribute is written with its full class name, under an alias, or later in an attribute group.
- A Preference on one of the classes below, which a factory or a closure used to build without looking at Preferences.

**A replacement with its own constructor must keep the parameters that Marko fills in.** Otherwise an `ArgumentException` names the missing one, at boot or when the object is first built. A replacement without a constructor needs no change.

| Package | Class | Constructor parameters to keep |
|---|---|---|
| `admin-auth` | `AdminAuthMiddleware` | `$intendedUrl` |
| `authentication` | `AuthMiddleware` | `$redirectTo`, `$intendedUrl` |
| | `GuestMiddleware` | `$redirectTo` |
| | `SessionGuard` | All |
| | `LoginThrottle` | `$cache`, `$maxAttempts`, `$decay`, `$lockout`, `$maxLockout`, `$rateLimitKeyResolver` |
| | `BcryptPasswordHasher` | `$cost` |
| `authentication-token` | `TokenGuard` | All |
| `authorization` | `AuthorizationMiddleware` | `$gate`, `$guard` |
| `database-mysql`, `database-pgsql` | `MySqlConnection`, `PgSqlConnection` | `$config`, `$charset`, `$transactionBackoff` |
| | `MySqlQueryBuilder`, `PgSqlQueryBuilder` | `$connection`, `$queryBuilderFactory`, and `$server` on MySQL |
| `database-sqlite` | `SqliteConnection` | `$config` |
| | `SqliteQueryBuilder` | `$connection`, `$queryBuilderFactory` |
| `database-readwrite` | `ReadWriteConnection` | `$write`, `$replicas`, `$replicaSelector` |
| | `WeightedReplicaSelector` | `$weights` |
| | `RandomReplicaSelector` | None |
| `filesystem-local` | `LocalFilesystem` | `$basePath`, `$isPublic` |
| `filesystem-s3` | `S3Filesystem` | `$client`, `$config` |
| `hashing` | `BcryptHasher` | `$cost` |
| | `Argon2Hasher` | `$memory`, `$time`, `$threads` |
| `log` | `Logger` | `$handlers`, `$channel`, `$minimumLevel` |
| | `LineFormatter` | `$format`, `$dateFormat`, `$escapeNewlines`, `$redactKeys` |
| | `JsonFormatter` | `$redactKeys` |
| `log-file` | `SizeRotation` | `$maxSize` |
| `log-stream` | `StreamLogHandler` | `$stream`, `$name` |
| `mail-smtp` | `SmtpMailer` | `$transport` |
| | `SmtpTransport` | None |
| `media-gd` | `GdImageProcessor` | `$maxPixels`, `$maxDimension` |
| `notification` | `NotificationSender` | `$queue`, `$notificationClaimStore` |
| `pubsub-pgsql` | `PgSqlPubSubConnection` | `$host`, `$port`, `$user`, `$password`, `$database`, `$sslMode` |
| `pubsub-redis` | `RedisPubSubConnection` | `$host`, `$port`, `$password`, `$database`, `$prefix`, `$scheme` |
| `queue-rabbitmq` | `RabbitmqConnection` | `$host`, `$port`, `$user`, `$password`, `$vhost`, `$tlsOptions` |
| `redis` | `RedisConnection` | `$host`, `$port`, `$password`, `$database`, `$scheme` |
| `webhook` | `CacheReplayGuard` | None |

PHP does not inherit parameter attributes, so repeat `#[SensitiveParameter]` on a `$password` parameter.

**Use a Preference instead of a binding for these classes.** Binding one of them to another class, or to a closure in a `boot` callback, now throws an `ArgumentException` in most cases:

```php
use Marko\Core\Attributes\Preference;
use Marko\Notification\NotificationSender;

// Before, in module.php: NotificationSender::class => MySender::class

// After
#[Preference(replaces: NotificationSender::class)]
readonly class MySender extends NotificationSender {}
```

A closure under `bindings` in an app module still works, except for the guards, `RedisConnection`, the two filesystems, and the MySQL, PostgreSQL and SQLite classes. Those take their values from a factory, and need a Preference.

**Plugins now also run on:**

- The replacement of the class they target, also when that class is requested directly.
- The guards from `AuthManager::guard()`, the disks from `FilesystemManager::disk()`, the hashers inside `HashManager`, and the Redis connections, database connections and query builders that a factory makes.
- The `readwrite` connection. `marko/debugbar` now records its queries.
- Readonly classes, which threw before.
- An object that a closure binding returns under another name. With `SomeInterface::class => fn () => new Service()`, the plugins on `Service`, or on its one interface with plugins, were skipped. `get()` now returns a wrapper, or a subclass that holds a copy of the object's state, so let the closure build the object instead of returning one that is shared elsewhere.

Two kinds of plugin now run twice for one call: one on `FilesystemInterface` when you use the injected default filesystem, and one on `ConnectionInterface` with the `readwrite` driver. Make sure a plugin that rewrites a path or counts queries allows for that. Two others ran twice and now run once: a plugin on an interface that is bound to a closure, and a plugin on `ComponentCollectorInterface` in `marko/layout`.

**These plugins now throw a `PluginException`:**

| Plugin | What to do |
|---|---|
| Plugins on two interfaces of one object, such as `ConnectionInterface` and `TransactionInterface`, also when a closure binding returns the object | Put them on one interface, or on the class if it is not `final` |
| A plugin on one interface of a `final` class, when code asks for another interface that the plugin wrapper cannot implement, or when a closure binding returns the class under another name | Remove `final`, or ask for the interface that has the plugin |
| A plugin on a class or interface with a method named like one that Marko's plugin code uses, such as `getPluginTarget()` | Rename the method |
| A plugin whose target is replaced by a class that does not extend or implement it | Extend or implement the target, or move the plugin to the replacement |
| A plugin on a replaced class whose replacement is `final`, or overrides the hooked method as `final` | Remove `final` |
| A plugin on the replaced class and one on the replacement, for the same method with the same sort order | Change one sort order |
| A hook on a method that takes a parameter by reference or returns by reference | Hook another method, or use a Preference |

A `final` class whose interface has a plugin can also give a plain `TypeError`. This happens when code asks for the class by its own name, for example as a constructor parameter, because the plugin wrapper is not an instance of the class. Remove `final`, or ask for the interface. See [Constraints](/docs/concepts/plugins/#constraints).

**Container changes:**

- A type hint on `Marko\Core\Container\Container` now gives the application's container, not a new empty one. Use `new Container()` if you want a private one. A binding or Preference that replaces the container has no effect any more.
- When both a class and its interface have plugins, requesting the class runs the class's plugins.
- A class whose interface has a plugin is now a generated subclass when you request it by class name. Calls it makes to its own hooked methods go through the plugin too.
- For a class behind an interface with a plugin, asking for another of its interfaces that declares a property now returns the plugin wrapper. It implements that interface, but it is not an instance of the class. Use the interface, or ask for the class by name.
- `has()` is now `true` for an interface that only a class with `#[Preference]` provides, as `get()` already returned it. Nullable parameters of controller actions, and packages that look for an optional cache, logger, mailer, queue or session, now use that class. Remove the `#[Preference]` if you do not want that. In 0.18, a Preference on an interface [throws](#a-preference-on-an-interface-throws).
- A replacement that loses to a higher-priority Preference no longer receives the `arguments` of the replaced class. Set its own if you build it directly.

### App Templates Win

A template in `app/` now always wins over the same template in `modules/`, and `modules/` wins over `vendor/`. Before, the package's template was usually rendered. Between two modules of the same source, the one that loads later wins.

- Look for templates that share a module name with a package, such as `app/blog` and `acme/blog`, or that use `templates_for`. Delete the ones you do not want rendered.
- A template that extends the original must name it by its full module name, `acme/blog::layout/base`. The short `blog::layout/base` now means the template itself.

See [Template Search Order](/docs/packages/view/#template-search-order).

### Invalid Validation Rules Throw

A rule that cannot be read now throws an `InvalidArgumentException` before any rule runs. Before, it was skipped or compared against `0`:

| Rules | What to do |
|---|---|
| `null` as the rules of a field | Use `[]` |
| `[$condition ? 'required' : null]`, or a nested array | Wrap the list in `array_filter()`, and flatten nested arrays |
| `min`, `max`, `between`, `regex`, `same`, `different`, `in` or `not_in` without a parameter | Add it. `'not_in:' . implode(',', $ids)` throws for an empty list, so use `new NotIn(...$ids)` |
| `min:abc` | Use a number |
| `['regex:/^a$/\|required']` | Write `['regex:/^a$/', 'required']` |
| A `regex:` pattern that does not compile | Fix the pattern |

Two rules now read their whole parameter:

- `date:M j, Y` checks the full format. Before, the part after the comma was ignored, so `Jan 2` passed.
- Quotes around a `regex:` or `date:` parameter are part of it. Change `date:"M j, Y"` to `date:M j, Y`.

### Config Keys Are Renamed or Removed

| Before | After |
|---|---|
| `vite.buildDirectory` | `vite.build_directory` |
| `vite.manifestFilename` | `vite.manifest_filename` |
| `vite.devServerUrl` | `vite.dev_server_url` |
| `vite.devServerStylesheets` | `vite.dev_server_stylesheets` |
| `vite.useDevServer` | `vite.use_dev_server` |
| `inertia.assetEntry` | `inertia.asset_entry` |
| `ratelimiter.trusted_proxies`, `debugbar.route.trusted_proxies` | `routing.trusted_proxies` |
| `mail.from.address` is `hello@example.com` | Empty, read from `MAIL_FROM_ADDRESS` |
| `authentication.password.driver` | Removed |
| `queue.connection` | Removed |

- An old Vite or Inertia key throws on first use and names the new key. This check is removed in 0.18. Environment variables such as `VITE_USE_DEV_SERVER` keep their names.
- The app does not boot while an old `trusted_proxies` key lists a proxy.
- `authentication.password.driver` never had an effect: passwords were hashed with bcrypt whatever it said. To use Argon2, install [`marko/hashing`](/docs/packages/hashing/) and set `HASH_DRIVER=argon2id`.
- `queue.connection` was not used either. Delete the key and calls to `QueueConfig::connection()`. The Redis connection of the queue is `queue-redis.connection`.

### Jobs Take Services in handle()

The container now passes services to a job's `handle()` and `failed()` methods. `ContainerAwareJobInterface` is removed:

```php
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Message;
use Marko\Queue\Job;

class SendReport extends Job
{
    public function __construct(
        private string $email,
    ) {}

    public function handle(
        MailerInterface $mailer,
    ): void {
        $mailer->send(
            Message::create()
                ->to($this->email)
                ->subject('Your report')
                ->text('Your report is ready.'),
        );
    }
}
```

A job with a plain `handle(): void` or `failed(Throwable $exception): void` keeps working. Otherwise:

- **Remove `setContainer()`, `setJobEnvelope()`, `releaseContainer()` and the container property** from your jobs, and type-hint the services. Type-hint `JobEnvelope` or `ContainerInterface` if the job used them.
- **Remove `#[\Override]` from `handle()` and `failed()`.** No interface declares them now, so the attribute is a fatal error.
- **Replace `$job->handle()`** on a `JobInterface` with `JobRunnerInterface::run($job, $queue)`, or `$container->call($job->handle(...))`.
- **Check optional parameters.** `handle(?LoggerInterface $logger = null)` got `null` before. Now it gets the logger when the container has one.
- **A push checks the job.** It throws a `QueueException` when `handle()` is missing or not public, or when the `failed()` of a `FailableJobInterface` job does not take the `Throwable` first.
- **Subclasses of `DispatchWebhookJob`, `SendNotificationJob` and `AsyncObserverJob`** must match the new `handle()` signatures. `AsyncObserverJob` accepts only event data wrapped with `JobEnvelope::wrap()`, also when you run it by hand.

See [Jobs That Need Container Services](/docs/packages/queue/#jobs-that-need-container-services).

### One Rule Decides Who Gets JSON

`Request::wantsJson()`, the middleware and all error handlers now use the same rule:

- **A JSON body without an `Accept` preference wants JSON.** This is what `fetch()` and curl send. The auth middleware now answers `401` instead of a redirect, the email verification and two-factor middleware answer `403`, and password confirmation answers `423`. Send `Accept: text/html` to keep the redirect.
- **`q` values count.** The higher `q` of HTML and JSON wins, and JSON wins a tie. With `marko/forms`, a failed form post that prefers HTML is now redirected back.
- **Only `application/json` and types that end in `+json` count.** `application/json-seq` does not.

`ExceptionRenderer::wantsJson()` is removed. Call `Request::wantsJson()`, and override `render()` to change the format in a subclass. See [JSON or HTML](/docs/packages/routing/#json-or-html).

### Trusted Proxies Have One Setting

`routing.trusted_proxies` replaces the separate lists of the rate limiter and the debugbar:

```bash title=".env"
ROUTING_TRUSTED_PROXIES=10.0.0.5,10.0.1.0/24
```

Move your list there and delete the old keys. Behind a proxy on this list:

- **`Request::ip()` is the visitor's address**, not the proxy's. Use `server('REMOTE_ADDR')` for the proxy's address.
- **The page cache uses the visitor's scheme and host.** List the public host names in `page-cache.trusted_hosts`, and clear the page cache once after you set the proxies.

Some rules are new:

- Only one family of headers is read: `X-Forwarded-*` by default, or `Forwarded` when `routing.trusted_proxy_headers` is `forwarded`. Have the proxy set or remove every header of that family, `X-Forwarded-Host` too.
- `X-Forwarded-Proto` counts only from a trusted proxy, and its last value counts instead of its first. With more than one proxy, the one next to the app must pass on the first one's value.
- `0.0.0.0/0` and `::/0` throw. Use `*`, and only when the app cannot be reached except through the proxy.
- An invalid entry throws a `TrustedProxyException`. The debugbar ignored it before. It also accepts address ranges now.

See [Behind a Proxy](/docs/packages/routing/#behind-a-proxy).

### user() Throws Outside a Request

Both guards now give the same answers in a command, a queue job or boot code:

| Call | Token guard before | Session guard before | Now |
|---|---|---|---|
| `check()`, `guest()` | `false`, `true` | Threw `SessionNotStartedException` | `false`, `true` |
| `user()`, `id()` | `null` | Threw `SessionNotStartedException` | Throw `AuthException` |
| `Gate::allows()`, `denies()`, `authorize()` | Decided as for a guest | Threw | Throw `AuthException` |

- Pass the user's id to a job instead of asking for the current user, or call `check()` first.
- On a route without `SessionMiddleware`, every call on the session guard throws `AuthException`. Change a `catch (SessionNotStartedException)` around a guard.
- `logoutOtherDevices()` outside a request now ends every session and remembered device of the user.
- The token guard now finds the user everywhere in a request, also in early global middleware, on 404 and 405 pages and in streamed responses. Check code there that relied on a guest.

In tests, call `$session->start()` on a `FakeSession` before you ask a `SessionGuard` for the user. After a `TestClient` request, the token guard keeps that request's user until you call `$client->resetRequestState()`.

See [Commands and Queue Jobs](/docs/packages/authentication/#commands-and-queue-jobs).

### Controllers, Routes and Forms

**Your own routing attributes.** A subclass of `#[Middleware]`, `#[WithoutMiddleware]`, `#[RoutePrefix]`, `#[DisableRoute]` or `#[InheritRoute]` now works like the attribute itself. Before, it was ignored. Check the controllers that use one, and remove it where you do not want its effect. See [Your Own Attributes](/docs/packages/routing/#your-own-attributes).

**Missing attribute classes.** An attribute on a controller class whose own class cannot be found now throws a `RouteException` at boot. The usual cause is a missing `use` line. In 0.17, an attribute from a Marko package that is not installed is still ignored. In 0.18 it [stops the boot](#missing-classes-stop-the-boot).

**Results that cannot be sent.** An action that returns an object such as a paginator, or a resource, throws a `RouteException` that names the action. A resource was sent as the text `Resource id #...` before. Return its content, for example `stream_get_contents($stream)`, or a `Response`.

**Oversized form posts.** When a request is larger than `post_max_size`, `post()`, `input()`, `files()`, `file()` and `hasFile()` throw a `RequestBodyTooLargeException`, which renders as a `413`. Before, the form was empty and the CSRF check usually answered `419`. Move your "upload too large" message to the `413`, and do not read the form in the code that renders it.

**Old input.** `isset($old['email'])` and Twig's `old.email is defined` are now always true, so that a template can print a missing field. Compare with `null`, or use `??`, to check whether a field was submitted.

### Time Values Are Durations

Time arguments and return values in the API are now PHP 8.6's native `Time\Duration` instead of integers. Passing an integer throws a `TypeError`:

```php
use Time\Duration;

// Before
$cache->set('stats', $stats, 600);
$queue->later(300, new SendDigest());

// After
$cache->set('stats', $stats, Duration::fromMinutes(10));
$queue->later(Duration::fromMinutes(5), new SendDigest());
```

The largest unit is the hour, so write 30 days as `Duration::fromHours(24 * 30)`. A `Duration` also cannot be a constant, a property default or an attribute argument. Keep an integer there and convert it where you use it.

The `TypeError` appears only when the line runs. A `$this->release(30)` inside a job's `handle()` passes every check until that job is released, so search for the calls instead of waiting for them to fail:

```bash
grep -rnE "(->|::)(set|setMultiple|add|increment|remember|later|release|attempt|block|create|withoutOverlapping|temporaryUrl|tooManyRequests|acquire|verify)\(" app modules tests
grep -rnE "uniqueFor\(|maxAge|new (WorkerOptions|SseStream|CachePolicy|LoginThrottle|RememberTokenManager|CurlSsrTransport)\(" app modules tests
```

#### Calls to change

| Package | Before | After |
|---|---|---|
| `cache` | `$cache->set($key, $value, 3600)` | `$cache->set($key, $value, Duration::fromHours(1))` |
| `cache` | `$cache->set($key, $value, 0)` | `$cache->forever($key, $value)` |
| `cache` | `$cache->remember($key, 300, $callback)` | `$cache->remember($key, Duration::fromMinutes(5), $callback)` |
| `cache` | `$cache->increment($key, 60)` | `$cache->increment($key, Duration::fromSeconds(60))` |
| `cache` | `$locks->create('name', seconds: 120)` | `$locks->create('name', expiresAfter: Duration::fromMinutes(2))` |
| `cache` | `$lock->block(waitSeconds: 5)` | `$lock->block(wait: Duration::fromSeconds(5))` |
| `queue` | `$queue->later(300, $job)` | `$queue->later(Duration::fromMinutes(5), $job)` |
| `queue` | `$this->release(30)` in a job | `$this->release(Duration::fromSeconds(30))` |
| `queue` | `uniqueFor(): int` in a job | `uniqueFor(): Duration` |
| `queue` | `new WorkerOptions(timeout: 60)` | `new WorkerOptions(timeout: Duration::fromSeconds(60))` |
| `ratelimiter` | `$limiter->attempt($key, 5, decaySeconds: 300)` | `$limiter->attempt($key, 5, decay: Duration::fromMinutes(5))` |
| `routing` | `new Cookie(name: 'a', maxAge: 3600)` | `new Cookie(name: 'a', maxAge: Duration::fromHours(1))` |
| `routing` | `HttpException::tooManyRequests(60)` | `HttpException::tooManyRequests(Duration::fromSeconds(60))` |
| `scheduler` | `->withoutOverlapping(90)` (minutes) | `->withoutOverlapping(Duration::fromMinutes(90))` |
| `authentication` | `$cookieJar->set($name, $value, minutes: 60)` | `$cookieJar->set($name, $value, lifetime: Duration::fromMinutes(60))` |
| `authentication` | `new RememberTokenManager($clock, lifetimeMinutes: 60)` | `new RememberTokenManager($clock, lifetime: Duration::fromMinutes(60))` |
| `authentication` | `new LoginThrottle(..., decaySeconds: 60, lockoutSeconds: 60, maxLockoutSeconds: 3600)` | `new LoginThrottle(..., decay: $decay, lockout: $lockout, maxLockout: $maxLockout)` |
| `webhook` | `$verifier->verify(..., 300, $id)` | `$verifier->verify(..., Duration::fromMinutes(5), $id)` |
| `page-cache` | `new CachePolicy(ttl: 600, tags: [])` | `new CachePolicy(ttl: Duration::fromMinutes(10), tags: [])` |
| `sse` | `new SseStream(heartbeatInterval: 15, timeout: 300)` | `new SseStream(heartbeatInterval: Duration::fromSeconds(15), timeout: Duration::fromMinutes(5))` |
| `sse` | `$limiter->acquire(360)` | `$limiter->acquire(Duration::fromMinutes(6))` |
| `filesystem-s3` | `$s3->temporaryUrl($path, 7200)` | `$s3->temporaryUrl($path, Duration::fromHours(2))` |
| `inertia` | `new CurlSsrTransport(timeoutSeconds: 5, connectTimeoutSeconds: 1)` | `new CurlSsrTransport(timeout: Duration::fromSeconds(5), connectTimeout: Duration::fromSeconds(1))` |
| `mail-smtp` | `$transport->connect($host, 587, 'tls', 10)` | `$transport->connect($host, 587, 'tls', Duration::fromSeconds(10))` |

The time arguments of `AmphpBroadcastingConfig`, `AmphpSseServer::stop()`, `MercureConfig`, `PusherConfig`, `SseConnectionLimiter` and `DatabaseQueue` change in the same way, and so do `pollInterval` of `SseStream`, `maxTime` of `WorkerOptions` and the sleeper closure of `ScheduleWorkCommand`. This matters only if you construct or call them yourself.

#### Return values to change

These methods and properties returned an integer and now hold a `Duration`:

| Package | Same name, new type | Renamed |
|---|---|---|
| `cache` | `CacheConfig::defaultTtl()` | |
| `session` | `SessionConfig::lifetime()` | |
| `ratelimiter` | `RateLimitResult::retryAfter()` | `RateLimiterConfig::defaultDecaySeconds()` is `defaultDecay()` |
| `routing` | `Cookie::maxAge()` | |
| `queue` | `QueueConfig::retryAfter()`, `timeout()` and each value of `queueRetryAfters()`; `RetryPolicy::backoffFor()`; `RetryDecision::$delay` | |
| `queue-redis` | `RedisQueueConfig::blockFor()` | |
| `scheduler` | | `ScheduledTask::getOverlapExpiresAfterMinutes()` is `getOverlapExpiresAfter()` |
| `webhook` | `WebhookConfig::$timeout`, `$retryDelay`, `$timestampTolerance` | |
| `page-cache` | `PageCacheConfig::defaultTtl()`, `CachePolicy::$ttl` | |
| `sse` | `SseStream::timeout()`, `SseConnectionLimiter::retryAfter()` | |
| `mail-smtp` | `SmtpConfig::timeout()` | |
| `authentication` | `getRetryAfter()` on the "too many attempts" exceptions, `AuthConfig::rememberLifetime()` | `RememberTokenManager::lifetimeMinutes()` is `lifetime()`, `minutesUntil()` is `timeUntil()` |
| `authentication-two-factor` | `TooManyTwoFactorAttemptsException::getRetryAfter()` | `TwoFactorLockedOutEvent::$lockoutSeconds` is `$lockout`, `getLockoutSeconds()` is `getLockout()` |
| `authentication-passkey` | `TooManyPasskeyAttemptsException::getRetryAfter()` | |

The other time getters on `AuthConfig`, `TwoFactorConfig` and `PasskeyConfig` drop `Seconds` from their names, for example `passwordResetExpireSeconds()` is now `passwordResetExpire()`.

Use [`Durations`](/docs/packages/core/#working-with-durations) to get a number or a readable text:

```php
use Marko\Core\Time\Durations;

$retryAfter = $exception->getRetryAfter();

Durations::toSeconds($retryAfter); // 45, a fraction rounds up
Durations::describe($retryAfter);  // "45 seconds"
```

> **Check comparisons and casts by hand.** Arithmetic or string interpolation with a `Duration` throws, but `$retryAfter > 30` and `(int) $retryAfter` do not. PHP only raises a notice or warning and gives a wrong result. Compare with another `Duration`, as in `$retryAfter > Duration::fromSeconds(30)`, or convert first.

#### Negative values throw

A negative time now throws `InvalidDurationException`, whether it comes from your code or from config. Before, a negative cache ttl meant "no expiry". If you relied on that, use `$cache->forever()`, or `0` for `cache.default_ttl`.

### Sort Directions Are an Enum

`orderBy()`, `orderByRaw()`, `EntityCollection::sortBy()` and `SearchCriteria` take PHP's global `SortDirection` enum:

| Before | After |
|---|---|
| `->orderBy('created_at', 'DESC')` | `->orderBy('created_at', SortDirection::Descending)` |
| `->orderByRaw('LENGTH(name)', 'DESC')` | `->orderByRaw('LENGTH(name)', SortDirection::Descending)` |
| `$collection->sortBy('name', descending: true)` | `$collection->sortBy('name', SortDirection::Descending)` |
| `$criteria->withSort('name', 'desc')` | `$criteria->withSort('name', SortDirection::Descending)` |
| `new SearchCriteria(sortDirection: 'desc')` | `new SearchCriteria(sortDirection: SortDirection::Descending)` |

Calls that use the default direction need no change. Add `use SortDirection;` in a namespaced file.

A direction that comes from a request needs a mapping of your own:

```php
use SortDirection;

$direction = match ($request->query('sort')) {
    'asc' => SortDirection::Ascending,
    'desc' => SortDirection::Descending,
};
```

PHP throws `UnhandledMatchError` for any other value, including a missing one. Add a `default` arm if you want a fallback.

Before, an unknown string such as `'descending'` silently sorted ascending in the query builder. If a list changes its order after the upgrade, its old call probably had such a typo.

`SearchException::invalidSortDirection()` is removed.

### Cacheable Takes ttlSeconds

The attribute argument in `marko/page-cache` now names its unit. The value is still an integer:

```php
// Before
#[Cacheable(ttl: 3600)]

// After
#[Cacheable(ttlSeconds: 3600)]
```

The old name throws an `Error` when the attribute is read.

A route placeholder in a tag, such as `tags: ['product-{id}']`, now throws a `PageCacheException` at boot. It was stored as that literal text, so purging `product-7` never found the page. Use a tag provider instead. See [Tagging Controller Actions](/docs/packages/page-cache-entity/#tagging-controller-actions).

### Database and Entities

#### Column types

- **Dates and integer enums.** A `DateTimeImmutable` or int-backed enum property without a `type:` was a `VARCHAR(255)` column. It is now `DATETIME` or `TIMESTAMP`, and `INT`. The next `db:migrate` in development changes existing columns, so review that migration. To keep the old column, declare `type: 'varchar'`. If `db:diff` keeps reporting a column, remove its `length:`, and write an enum default in the column's type: `default: 1` for `INT`, `default: '1'` for `varchar`.
- **Unknown types throw.** A property type without a known column type throws an `EntityException`. Declare `type:` together with `#[Cast]`.
- **`nullable:` must agree with the property type.** `#[Column(nullable: true)] public string $note` throws an `EntityException`. Before, the argument was ignored.
- **Defaults that never worked throw.** Replace an array in `#[Column(default: ...)]` with an initial value on the property, `public array $tags = [];`. Replace an enum case with its stored value, such as `default: 'draft'`.

#### Saving and deleting entities

`save()` and `delete()` now throw when they cannot write to the row the entity came from, and a rollback now takes back what `save()` did to the entity.

**A changed primary key throws.** When you load row 1, set `$post->id = 2` and call `save()` or `delete()`, both throw a `RepositoryException` before any event, and nothing is written. Before, row 2 was updated or deleted.

- To change a key, run the `UPDATE` with the query builder.
- To delete another row, load that entity.
- To insert a copy, save a `clone` with its key set to `null`, or to the new key when you set keys in PHP. Attach clones of its companions.
- A repository that writes by key with its own SQL can call the protected `assertPrimaryKeyUnchanged($entity)` first.

**Deleting an entity loaded without its key throws** a `RepositoryException`. Before, `delete()` ran with a `NULL` key, deleted nothing and dispatched `EntityDeleted`, or failed with a PHP `Error`. Include the key column in `select()`.

**Saving an entity whose row does not exist throws** an `EntityRowMissingException`, a `RepositoryException`, and `EntityUpdated` is not dispatched. Before, when the `UPDATE` matched no row, `save()` returned as if it had worked and dispatched `EntityUpdated`. This covers a row deleted in the meantime, and an auto-increment key set by hand, also in an `EntityFactory` state. An update that matches a row but changes nothing does not throw. MySQL and MariaDB run one extra query for it.

- To insert, leave an auto-increment key `null`. For a fixed key, use `insertBatch([$entity])`.
- Where a deleted row is fine, catch the exception:

```php
use Marko\Database\Exceptions\EntityRowMissingException;

try {
    $this->postRepository->save($post);
} catch (EntityRowMissingException $e) {
    // Someone deleted the post in the meantime
}
```

- If your app deletes the current user and then calls `logout()`, log out first. Or ignore `EntityRowMissingException` in your user provider's `updateRememberToken()` when the token is `null`. See [User Provider Requirements](/docs/packages/authentication/#user-provider-requirements).
- A test double whose `execute()` returns 0 for an `UPDATE` must return 1, or return a row from `query()`.

**A rollback also takes back what `save()` did to the entity.** Before, after a rollback, an inserted entity kept the key of the row that was gone, and a saved entity counted as saved. Saving it again did nothing, also in the next attempt of `transaction(attempts: n)`, and the transaction committed without the row or the change. Now, when the transaction or savepoint it was saved in is rolled back:

- An inserted entity is new again. Its generated key and the timestamps `save()` filled are unset.
- An updated entity has its changes pending again.
- The next `save()` writes it.
- Entities are restored before `afterRollback()` callbacks run.

To keep the key of a rolled-back row, copy it to a variable first. In an `afterRollback()` callback, copy `$entity->id` when you register it. Code that rebuilt entities to save them again after a rollback can go. A connection of your own that implements `TransactionInterface` should also implement `EntityRollbackInterface`: return `$this->transactionState->entityRollbackLog()`, or the log of the connection it wraps.

See [Saving a Missing Row or a Changed Key](/docs/packages/database/#saving-a-missing-row-or-a-changed-key).

**Other changes:**

| What you do | Before | Now |
|---|---|---|
| Create a repository for an entity with two primary key columns | `save()` and `delete()` used only the last key column | Throws a `RepositoryException`. Use one auto-increment key and a unique index, or the query builder |
| Save an entity that was loaded without its key, or whose key you set to `null` | Inserted a new row | Throws a `RepositoryException`. Include the key column in `select()` |
| Change a property that was not selected, or attach a companion to a loaded entity | Ignored | Saved. The companion's columns must exist |
| Save an entity you built by hand with the auto-increment key of an existing row | Wrote nothing | Updates that row |
| Save an entity with an unset property | PHP `Error` | Uses the column default, or throws an `EntityException` when there is none |

#### Failed statements in a PostgreSQL transaction

Committing a transaction in which a statement failed now throws. Before, when a statement inside a transaction failed and the app caught the exception and carried on, `transaction()` returned normally and `commit()` did not throw. But PostgreSQL had aborted the transaction, so nothing was stored, and `afterCommit()` callbacks ran anyway.

Now the commit throws `Marko\Database\Exceptions\TransactionException` ("A statement failed inside this transaction, so the database aborted it and nothing was committed"), with the server's `25P02` error as the previous exception. The transaction counts as rolled back: entities saved in it are put back, `afterRollback()` callbacks run, and `afterCommit()` callbacks do not. `transaction(attempts: n)` does not retry it.

A nested `transaction()` whose callback swallowed a failure throws the same exception when it ends. Its savepoint is rolled back, so the outer transaction can go on.

When a statement in a transaction fails, let the exception end the transaction, or roll back. To let one statement fail and keep the rest of the work, run it in a nested `transaction()`, which is a savepoint, and catch the exception outside that call:

```php
use Marko\Database\Exceptions\QueryException;

$connection->transaction(function () use ($connection): void {
    $this->orderRepository->save($order);

    try {
        $connection->transaction(fn () => $this->auditLog->record($order));
    } catch (QueryException $e) {
        // The audit entry is lost, the order is still saved
    }
});
```

#### Queries

- **`findBy()`, `findOneBy()` and `existsBy()`** throw a `RepositoryException` for a `null` value or an empty array. Use `query()->whereNull('column')` for rows without a value, and `findAll()` or `count()` for all rows.
- **A column name in `findBy()`, `findOneBy()` and `existsBy()`**, such as `created_at`, now works like its property name. The value goes through the property's cast, so pass the PHP value, not an encoded JSON string. An encrypted column throws an `EntityException`, because it cannot be searched. Before, the lookup found nothing.
- **`whereRaw()` with an `OR`** is now wrapped in parentheses when the query has other conditions, so every condition applies to it. Such a query now returns, updates or deletes fewer rows:

  ```sql
  -- Before
  WHERE tenant_id = ? AND title = ? OR title = ?

  -- After
  WHERE tenant_id = ? AND (title = ? OR title = ?)
  ```

  Review queries that relied on the old result. For a real alternative, put the whole condition in one `whereRaw()`.
- **Repeated `having()` calls** are combined with `AND`. Before, the last call replaced the earlier ones. If you relied on that, build the query with only the last one.
- **Each raw expression must be a complete condition.** In a query with other conditions, `a = 1 ORDER BY b`, or a parenthesis that another call closes, is now a SQL error. Use `orderByRaw()`, or put the whole condition in one call.
- **`count()` and the other aggregates** now include joins, so a joined query can return another number. They throw an `InvalidAggregateException` after `distinct()`, `groupBy()`, `having()`, `limit()`, `offset()` or `union()`, which were ignored. Count before you set the limit and offset.
- **`min()` and `max()`** can return a string, for text and dates. Widen the type that receives the result.
- **`first()`** no longer leaves `limit(1)` on the builder for a later `get()`.
- **`orderBy()` on an invalid JSON path** throws an `InvalidJsonPathException`. On SQLite, a valid JSON path now really sorts the rows.
- **`with()` on a repository or builder you construct yourself** throws without a `RelationshipLoader`. Before, it loaded nothing. Let the container build the repository, or pass the loader.
- **Collections.** `EntityCollection` now renumbers its entities from 0 when you build it from an array with custom keys. `groupBy()` keys can be integers for static analysis, so cast them where you need a string.

#### Seeders and data migrations

- `db:seed` now runs `#[Seeder]` classes in `src/Seed` of every package and module. Remove the attribute from a class that must not run.
- `db:migrate` now runs the data migrations in `src/Data` of every module. A file there that returns something else, such as an array, makes it fail. Move those files to another folder. Files that declare a named class, interface, trait or enum are skipped.
- The same file name in `Data/` and `src/Data/` of one module throws a `MigrationException`. Keep the one that is already recorded.
- `db:rollback` now also works after a data migration has run. Data migrations have their own batch, so undoing a whole `db:migrate` that ran both kinds takes `marko db:rollback --step=2`.

### Login, Sessions and the Admin Area

**Return to the requested page.** `AuthMiddleware` and `AdminAuthMiddleware` now remember the page a guest asked for, in the session, before they redirect to the login. The admin login uses it. In your own login, redirect to `IntendedUrlInterface::pull($default)`. See [Logging In](/docs/packages/authentication/#logging-in).

- To turn it off, set the middleware's `intendedUrl` argument to `null` in the `arguments` of an app module. This is needed for a custom guard that is neither stateless nor uses the session.
- A subclass of one of these middleware that is not a Preference does not get the module's `arguments`. In an app without a session driver, set `'intendedUrl' => null` for it.
- The redirect targets are now config: `authentication.redirects.login` and `authentication.redirects.home`, with the old defaults `/login` and `/`.
- A package in `vendor/` that sets the same arguments for these middleware stops the boot. Set them in `app/` or `modules/`.

**Sessions.** The session cookie is sent again once more than half of `session.lifetime` has passed. A proxy or CDN that caches pages for visitors with a session skips those responses. `SessionInterface::all()` also returns the time of the last cookie under `_cookie_sent_at`, so ignore that key when you compare or export session data. Nothing changes with `expire_on_close` on.

**Guards.** A plugin on `GuardInterface` must not change the result of `getName()`.

**Remember-me and reset tokens.** `marko/authentication-database` now keeps one remember-me token per device, in `remember_tokens`. `marko/admin-auth` requires the package, so an admin app now keeps its password reset tokens in `password_reset_tokens` instead of the cache.

- Users who are remembered now stay signed in. Logging out also ends their old token, if it belongs to that device.
- In an admin app that did not use `marko/authentication-database`, reset links sent before the upgrade stop working. Users request a new one.
- Schedule `marko auth:clear-tokens` and `marko auth:clear-reset-tokens` to delete expired rows.
- `RememberToken` and `RememberTokenRepository` moved. See [Removed and moved](#removed-and-moved).
- If your app has its own `remember_tokens` table, `db:migrate` may generate changes to it. An entity of your own for that table collides with Marko's. Rename your table, or use Marko's.
- A package in `vendor/` that binds `RememberTokenStorageInterface` stops the boot. Bind your own storage in an app module.

**API token abilities.** With a token guard, the Gate now requires the token to grant the ability for every signed-in user. Before, it did not check this when the user class does not implement `AuthorizableInterface`. Issue tokens with the abilities they need. `TokenGuard::hasAbility()` is now `false` when the guard has no user.

**Your own `Gate`.** The Gate now takes a closure that returns the guard, and asks for the guard at every check. This matters if you build a `Gate` yourself, replace it with a class that has its own constructor, or set its `guard` argument in `module.php`:

```php title="module.php"
use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authorization\Gate;
use Marko\Core\Container\ContainerInterface;

return [
    'arguments' => [
        Gate::class => [
            'guard' => fn (ContainerInterface $container): Closure => fn (): GuardInterface => $container
                ->get(AuthManager::class)
                ->guard('api'),
        ],
    ],
];
```

**Admin prefix.** `admin.route_prefix` now moves the whole admin area, including the panel and API routes. If you use another prefix than `/admin`:

- Update bookmarks, API clients and links to `/admin/...`, which is now a 404.
- Put `#[RoutePrefix(config: 'admin.route_prefix')]` on your own admin controllers if they should move too.
- Run `marko discovery:cache` again after you change the prefix.

The prefix must start with `/` and cannot be `/` itself, or the boot fails. A subclass of a panel or API controller now gets the prefix added in front of its routes, so shorten `#[Get('/admin/login')]` to `#[Get('/login')]`. If you render `admin-panel::auth/login` yourself, pass `loginUrl`.

**Admin dashboard.** A widget now declares its id, label and sort order in `#[DashboardWidget]`, and the dashboard shows it. Remove `getId()`, `getLabel()` and `getSortOrder()`, and a heading that the widget prints itself. An overridden dashboard template must loop over `widgets` and print each `label` and the unescaped `html`. The sidebar now receives its menu items. See [Creating Dashboard Widgets](/docs/packages/admin/#creating-dashboard-widgets).

**Admin permissions.** `hasPermission('catalog.products.view')` is now `true` for a role that holds `catalog.*`, as it already was on routes. Make the same change in your own `AdminUserInterface` class, for example with `PermissionPattern::matches()`. If you replaced the permission registry with a stricter `matches()`, override `hasPermission()` too.

**Admin API.** `GET /admin/api/v1/sections/{id}` now lists only the menu items the user has permission for. Your own `AdminSectionRegistryInterface` must throw `AdminException::sectionNotFound()` for an unknown id. Any other exception is a server error, not a 404.

### Mail and Notifications

**Mail:**

- **Exceptions moved** from `Marko\Mail\Exception` to `Marko\Mail\Exceptions`. Change the `use` statements. `catch (MailException)` now also catches invalid addresses, attachment errors and a missing driver.
- **`Message::view()` works without wiring.** `ViewMailer` and its `ViewInterface` are removed. Delete your wiring and install an engine, `marko/view-twig` or `marko/view-latte`. Without one, a message with a template throws. Before, it was sent without its HTML body.
- **An injected `MailerInterface` is a plugin wrapper**, so `$mailer instanceof SmtpMailer` is `false`. If you must check the driver, check for `PluginInterceptedInterface` and use `getPluginTarget()`.
- **Sort orders 0 and 100 on `MailerInterface::send()` are taken.** Give your own `#[Before]` plugin another number, or the app does not boot.
- **Requesting `SmtpMailer` by its class name** now opens the connection. Request it only when you are about to send.

**Notifications:**

- **`queue()` pushes one job per channel and recipient**, so a failed channel is retried alone. Update tests that expect one job.
- **Channels are decided when you call `queue()`**, not in the worker. A channel that is not registered throws there, so register it in the process that queues too. A custom batch channel needs `register($name, $channel, batch: true)`.
- **Queued deliveries no longer go through `send()`.** Override or hook `NotificationSender::sendOn()` instead, which runs for direct and queued sends.
- **`forNotifiable()` and `unread()` are removed** from `NotificationRepositoryInterface`, because they loaded every row:

| Before | After |
|---|---|
| `$repository->forNotifiable($user)` | `$repository->paginate($user)` or `$repository->latest($user, 10)` |
| `$repository->unread($user)` | `$repository->paginate($user, readState: ReadState::Unread)` or `$repository->latest($user, 10, ReadState::Unread)` |

**Your own `notification_claims` table.** `marko/notification-database` adds an entity for a table of this name. If your app already has one, the entity registered last wins without an error, and `db:migrate` may generate changes that turn your table into Marko's. Before you run `db:migrate`, change the table name on your entity, and write a migration that renames the table. `db:migrate` runs waiting migrations first, so your table is renamed before it compares the schema.

`marko/notification-database` now requires `marko/pagination`. Page sizes follow `pagination.per_page` and `pagination.max_per_page`.

### Queues, Webhooks and Scheduled Tasks

- **`queue:retry --all`** skips a job it cannot retry, goes on with the rest and exits with 1. Before, it stopped at that job.
- **`RabbitmqQueue::size()`** throws when the broker cannot be reached. Before, it returned 0.
- **Queued webhooks work without your own binding.** `marko/webhook` now ships and binds `WebhookAttemptRepositoryInterface`, which extends `RepositoryInterface`. Delete your own class and binding, or make the class extend `Repository`. A package in `vendor/` that binds the interface stops the boot: there, put a Preference on the class `WebhookAttemptRepository`.
- **An invalid cron expression throws** an `InvalidCronExpressionException` at boot, also when only one part is wrong, as in `0,99 * * * *`. Before, the invalid part never ran.
- **`*/n` for days of the month and months counts from 1**, as cron does. `*/2` runs on days 1, 3 and 5, not on 2, 4 and 6. Write `2-31/2` to keep the old days.
- **Weekday ranges that end in 7**, such as `1-7`, now run. Before, they never did.

### Failed File Operations Throw

Several file operations used to return `false`, raise a PHP warning or skip the file. They now throw, with the operating system's reason in the message.

**Local disks.** `delete()`, `copy()`, `move()`, `makeDirectory()` and `deleteDirectory()` in `marko/filesystem-local` throw `PermissionException` when the operation fails, and never return `false`. Other drivers, such as `marko/filesystem-s3`, are unchanged, so keep the check of the return value as well if your code can run on one of them. For a local disk, replace the check with a `catch`:

```php
use Marko\Filesystem\Exceptions\PermissionException;

// Before
if (!$filesystem->delete('reports/old.csv')) {
    $logger->warning('Could not delete the report');
}

// After
try {
    $filesystem->delete('reports/old.csv');
} catch (PermissionException $e) {
    $logger->warning('Could not delete the report', ['exception' => $e]);
}
```

- `copy()` and `move()` throw `FileNotFoundException` when the source disappears during the call.
- `deleteDirectory()` stops at the first entry it cannot remove.
- `read()` on a directory throws `FilesystemException` instead of returning an empty string.
- `MediaManager::delete()` throws when it cannot delete the local file, and keeps the database row.

**Discovery.** A module directory, `composer.json` or PHP source file that exists but cannot be read throws `ModuleException`. Before, Marko skipped it, so a route or an observer could go missing with no message. If the boot fails after the upgrade, fix the permissions of the file named in the exception.

**Other operations that now throw:**

| Operation | Exception |
|---|---|
| `marko discovery:clear` cannot delete the cache | `DiscoveryCacheException` |
| `marko/session-file` cannot create the session directory | `SessionWriteException` |
| `marko/docs-fts` cannot create the index directory | `DocsException` |

Exception messages no longer start with the PHP function name: `Failed to open stream: Is a directory` instead of `file_put_contents(): Failed to open stream: Is a directory`. Some messages about times are reworded too, for example "90 seconds" instead of "90s". Update any test or log filter that matches the old text.

### S3 and Media

**`info()` on S3** now reports the real visibility. Before, it was always `private`.

- It needs the `s3:GetObjectAcl` permission and makes two requests. Without the permission, or on a service that refuses the request, it throws a `FilesystemException`. Use `size()`, `lastModified()` or `mimeType()` when you need only one value. They do not need the permission.
- `FileInfo::$visibility` is `null` on a service without ACLs, such as Cloudflare R2. `isPublic()` and `isPrivate()` are then both `false`.
- A subclass that overrides `info()` no longer changes `size()`, `lastModified()` and `mimeType()`. Override those too.

**Disk config.** A `public` value that is not a boolean throws an `ArgumentException` instead of a `TypeError`. Use `true` or `false`.

**Media.** `marko/media` now binds its own manager, URL generator, attachment service and repositories. Your bindings in `app/` and `modules/` still win, and you can delete repositories that the shipped ones replace. A package in `vendor/` that binds one of these interfaces stops the boot: there, put a Preference on the class that Marko binds, such as `MediaManager` or `MediaRepository`.

**Imagick thumbnails** keep their proportions, as with GD. `thumbnail()` with 80 turns a 200 x 100 image into 80 x 40, not a padded 80 x 80. Crop or pad them yourself if you need squares.

### Malformed URLs Are Refused

Marko now parses URLs with PHP's `Uri` extension instead of `parse_url()`, which let malformed URLs through. Well-formed URLs behave as before, and generated URLs and signatures do not change.

**Route paths.** `route()` throws `UrlGenerationException` when the route's static path contains a raw space, a non-ASCII character, `"`, `<`, `>`, `^`, a backtick, `\` or `#`, or starts with `//`. Browsers rewrite these characters, so such a generated link never matched its route. Write them percent-encoded in the attribute:

```php
// Before
#[Get('/café', name: 'cafe')]

// After
#[Get('/caf%C3%A9', name: 'cafe')]
```

**Other packages:**

| Package | Now refused |
|---|---|
| `routing` | `sign()` refuses a non-ASCII host, a control character, a malformed port, and a scheme without a host such as `mailto:` |
| `webhook` | Control characters, empty host labels (`a..b`), a label that starts with a hyphen, two `@` in the host part, malformed ports |
| `http-guzzle` | With `resolve_to`, any host that is not a plain DNS name or an IP address. Write international names as punycode |
| `authentication-passkey` | An allowed origin with a non-ASCII letter, space, backslash or <code>&#124;</code> in its host, or a malformed port |
| `validation` | The `url` rule fails a host that ends in a number but is not an IPv4 address, and a malformed port |
| `broadcasting-mercure` | A public URL that is neither an `http(s)` URL nor a path |
| `testing` | `TestClient` throws for a URL it cannot read, such as `localhost:8000/x` without a scheme |

The hyphen rule in `webhook` and the host rule in `http-guzzle` are already in 0.16.1.

In `marko/forms`, a malformed `Referer` or `Host` header can now lead to a different redirect after a failed submission. The target is always a local path.

### Vite and Inertia

The renamed keys are in [Config Keys Are Renamed or Removed](#config-keys-are-renamed-or-removed).

**Dev server.** `local`, `dev` and `development` use the Vite dev server, and every other environment name reads the build manifest. Set `VITE_USE_DEV_SERVER` to `true` or `false` to choose yourself.

**Inertia server-side rendering:**

- Marko now posts to `/render` on `inertia.ssr.url`, which is what Inertia's own server expects. A custom server must serve `/render`, and a custom `SsrTransportInterface` must not add it again. Remove a query string from the URL.
- An answer that cannot be used throws an `SsrException` in development. In other environments it is logged and the page falls back to client rendering. Set `INERTIA_SSR_ENABLED=false` where you do not want SSR.
- The default `<title>` is left out when the rendered head has one.

### Cache, Redis and Pub/Sub

- **All services share one array cache** with `marko/cache-array`. Two services that use the same key now need their own prefix. Rate limits now work with this driver too, so a test that sends many requests to one application can get a `429`. Boot a new application for each test, or call `clear()`.
- **A failed connection throws Marko's exception.** The original is in `getPrevious()`:

| Package | Before | Now |
|---|---|---|
| `redis`, `cache-redis`, `queue-redis` | A Predis exception | `RedisConnectionException` |
| `pubsub-redis`, `pubsub-pgsql` | An Amp exception | `PubSubException` |

Keep catching Predis exceptions for a command that fails after the connection is open.

### Development Tools

- **`marko up` starts the pub/sub listener** when the app has a driver, a message handler and a channel. Remove your own `pubsub` entry from `dev.processes`, or set `'pubsub' => false` in `config/dev.php`. Otherwise two listeners handle each message twice.
- **`devai:install` and `devai:update` exit with 1** when there is no agent to install for or a name is unknown. In CI, pass `--agents=...` or skip the command. To repair a wrong list in `.marko/devai.json`, run `marko devai:install --agents=<name,name> --force`.
- **`devai` no longer overwrites a config file it cannot read**, such as an `mcp.json` with comments. It exits with 1 and shows the entry to add by hand. Once the `marko-mcp` entry is there, it leaves the file alone and only prints a notice.
- **Junie's files moved** from `junie/` to `.junie/`. Run `marko devai:update`, move your own text and skills, and delete `junie/`.
- **Package skills** are now copied for Claude Code, Cursor and Copilot too, so `marko devai:update` adds new folders to your project.
- **The MCP server refuses `auth:clear-reset-tokens`** unless `MCP_ALLOW_DESTRUCTIVE=true`. That setting applies to every destructive command in your allowlist.

### Other Behavior Changes

- **`setLocale()` changes the locale for every service**, for the rest of the request. To translate one string in another language, pass `$locale` to `get()` or `choice()`.
- **Translations in a module's `lang/` folder are now read.** When two modules of the same source set one key to different text, loading that group throws a `TranslationException`. Set the key in `app/` or in the project's `lang/` folder to choose the text.
- **Inject `SearchDriverFactoryInterface` instead of `SearchInterface`**, and call `create('posts', new Post())`. `marko/search` no longer binds `SearchInterface`, which never resolved. Your own binding still works.
- **Pagination cursors are URL-safe base64.** Old cursors still work. Code that decodes a cursor without `Cursor::decode()` must accept `-` and `_`. During a rolling deploy, a 0.16 server throws for a new cursor with one of these characters.
- **`HashManager::verify()` uses the bcrypt hasher for a bcrypt hash**, whatever `HASH_DRIVER` is. A value over 72 bytes never matches such a hash.
- **`LOG_MAX_FILE_SIZE` now works.** `SizeRotation` starts a new file at that size, in bytes. Before, it always did so at 10 MB, which is still the default. A value of `0` is refused.
- **`FakeConfigRepository` is as strict as the real one.** `getString()`, `getFloat()` and `getArray()` throw a `ConfigException` for a value such as `null`. Give the fake the value your code needs.
- **All services share one filesystem manager.** A disk replaced with `useDisk()` is now replaced for every service that injects `FilesystemManagerInterface`.
- **`marko/errors-advanced` works without a binding.** You can remove your own binding of `ErrorHandlerInterface` to `AdvancedErrorHandler`.
- **Migrations work with the `readwrite` driver.** They use `connections.write`, so you can remove connection settings that you repeated at the top level. `DatabaseConfig::$driver` is now the real driver, such as `pgsql`. `db:diff` reads the schema from the primary, so a replica that lags behind no longer causes false changes.
- **An exception in a shutdown function** stops the shutdown functions after it, as in plain PHP. `get_exception_handler()` returns a closure now.
- **Guzzle options are checked more strictly.** An option value that Guzzle 8 rejects, such as a header value that is not a string, throws `InvalidRequestOptionException`. Custom HTTP methods are sent in upper case.
- **Queue retries wait at most 24 hours** when neither the job nor `queue.backoff` sets a backoff. This affects jobs that reach 14 attempts or more. Webhook retries have the same cap, unless `webhook.retry_delay` is longer.
- **`max_per_page` must be at least 1** in the `pagination` and `search` config. A lower value throws `PaginationException` or `SearchException`. Before, it turned every page size into 1.
- **`purgeUrl()` in `marko/page-cache-file`** also finds the page when you pass its path unencoded, such as `/café`. It returns `false` for a URL whose host cannot be read.
- **`queue:work --sleep` refuses a negative value** when the command starts.
- **Remember-me tokens and verification links last exactly the configured time** across a daylight saving change. Nothing changes if your app clock uses UTC.

### Custom Implementations

If you implement or extend one of these, change its signature to match. PHP stops with a fatal error when it loads a class with the old one.

| Contract | New signature |
|---|---|
| `CacheInterface` | `set(string $key, mixed $value, ?Duration $ttl = null): bool` |
| | `setMultiple(array $values, ?Duration $ttl = null): bool` |
| | `add(string $key, mixed $value, ?Duration $ttl = null): bool` |
| | `increment(string $key, Duration $ttl): int` |
| | `remember(string $key, ?Duration $ttl, callable $callback): mixed` |
| `LockFactoryInterface` | `create(string $name, Duration $expiresAfter): LockInterface` |
| `LockInterface` | `block(Duration $wait): void` |
| `LockStoreInterface` | `acquire(string $name, string $owner, Duration $expiresAfter): bool` |
| `QueueInterface` | `later(Duration $delay, JobInterface $job, ?string $queue = null): PushResult` |
| | `release(JobInterface $job, ?Duration $delay = null): bool` |
| `JobInterface` | `release(?Duration $delay = null): void` |
| `UniqueJobInterface` | `uniqueFor(): Duration` |
| `WorkerInterface` | `work()` takes `?Duration $sleep = null`, where null pauses 3 seconds |
| `ProcessControlInterface` | `startTimer(Duration $after, Closure $onTimeout): void` |
| `RateLimiterInterface` | `attempt(string $key, int $maxAttempts, Duration $decay): RateLimitResult` |
| `CookieJarInterface` | `set(string $name, string $value, ?Duration $lifetime = null): void` |
| `TaskMutexInterface` | `acquire(string $name, Duration $expiresAfter): bool` |
| `BackgroundCommandLauncherInterface` | `launch()` takes `?Duration $mutexExpiresAfter` as its last argument |
| `WebhookReplayGuardInterface` | `claim(string $webhookId, Duration $ttl): bool` |
| `SocketInterface` (`mail-smtp`) | `connect(string $host, int $port, ?string $encryption = null, ?Duration $timeout = null): void` |
| `ContainerInterface` (`core`) | `bind(string $interface, string\|Closure $implementation): void` is new |
| | `call(Closure $callable, array $arguments = []): mixed` |
| `PluginInterceptedInterface` | `getPluginTargetClass(): string` is new |
| `JobInterface`, `FailableJobInterface` | `handle()` and `failed()` are no longer declared |
| `JobRunnerInterface` | `callFailed(FailableJobInterface&JobInterface $job, Throwable $exception): void` replaces `withContainer()` |
| `ValidatorInterface` | `validate()`, `validateOrFail()`, `passes()` and `fails()` take `array $messages = []` last |
| `Subscription` (`pubsub`) | `getIterator(?Duration $idleAfter = null): Generator`. Yield `null` each time `$idleAfter` passes without a message |
| `NotificationRepositoryInterface` | `unreadCount(NotifiableInterface $notifiable, ?string $type = null): int`, and new `paginate()` and `latest()`. See the [API reference](/docs/packages/notification-database/#notificationrepositoryinterface) |
| `WebhookAttemptRepositoryInterface` | Extends `RepositoryInterface`, so `save()` returns `void` |
| `DashboardWidgetInterface` | Only `render()` |
| `QueryBuilderInterface` | `orderBy(string $column, SortDirection $direction = SortDirection::Ascending): static` |
| | `orderByRaw(string $expression, SortDirection $direction = SortDirection::Ascending): static` |

- **Plugins** on these methods need the same parameter types. A `#[Before]` plugin on `later()` takes `Duration $delay`.
- **Session handlers** read `SessionConfig::lifetime()` as a `Duration`. Replace `$sessionConfig->lifetime() * 60` with `Durations::toSeconds($sessionConfig->lifetime())`. In 0.18, `lifetime` is a [property](#config-classes-have-properties).
- **Page cache drivers** read `CachePolicy::$ttl` as a `Duration`. Zero still means the default ttl.
- **HTTP client drivers** (`HttpClientInterface`) receive a float such as `30.0` as the `timeout` option from the webhook, Mercure and Pusher packages. It was an integer.
- **Query builders and search drivers** can turn the enum into `ASC` or `DESC` with `SortDirectionConverter::toSql()` from `marko/database`.
- **Subclasses of `AmphpSseServer`** return a `Duration` from `idleConnectionTimeout()` and `streamTimeout()`. **Subclasses of `Worker`** take a `Duration` in `pause()`.
- **Subclasses of `ValidationErrors`** add `?string $rule = null` to `add()`. **Subclasses of `NotificationManager`** add `bool $batch = false` to `register()`.

In tests, `FakeQueue` records each delay as a `Duration`, and `FakeCookieJar::set()` takes one. A test that registers the `module.php` of `marko/authentication` or `marko/admin-auth` by hand must also pass its `arguments`.

#### Changed constructors

These matter only if you build the class with `new`, or extend it with your own constructor. The container passes the new values by itself, and `Container` implements `ObjectFactoryInterface`.

| Class | Constructor now |
|---|---|
| `AuthManager` | `$objectFactory` is new, after `$rememberTokenManager`. An optional `$activeRequest` is last |
| `SessionGuard`, `TokenGuard` | An optional `$activeRequest` is last |
| `Router` | Optional `$activeRequest` and `$trustedProxies` are new, at the end |
| `Gate` | `$guard` is a closure that returns the guard |
| `TokenGuardFactory` | `$objectFactory` and `$activeRequest` are new, at the end. `create()` returns `GuardInterface` |
| `MySqlConnectionFactory`, `PgSqlConnectionFactory` | `$objectFactory` is new, before `$charset` |
| `SqliteConnectionFactory` | `($objectFactory)` |
| `MySqlQueryBuilderFactory` | `($connection, $objectFactory, $server)` |
| `PgSqlQueryBuilderFactory`, `SqliteQueryBuilderFactory` | `($connection, $objectFactory)` |
| `RedisConnectionFactory` | `($config, $objectFactory)` |
| `LocalFilesystemFactory` | `($paths, $objectFactory)` |
| `S3FilesystemFactory` | `($objectFactory)` |
| `HasherFactory` | `($container)` |
| `HealthCheckRegistry` | `($healthConfig, $container)` |
| `JobRunner` | `($container, $eventDispatcher)`, without the envelope |
| `CsrfTokenManager` | `($session, $sessionKey)`, without the encryptor |
| `ClientIpResolver` | `()` |
| `DatabaseNotificationRepository` | A `PaginationConfig` is fourth |
| `NotificationSender` | An optional `$notificationClaimStore` is last |
| `DashboardController` | A `DashboardWidgetRenderer` is last |
| `LoginController` (`admin-panel`) | An `AdminIntendedUrl` is last |
| `PubSubDetector` | `readonly`, and takes the container and the config repository. Override `detect()` |
| `TestCommand` (`mail`) | `($mailer)` |

A connection class that calls `ConnectionFactoryInterface::make()` in its own constructor throws a `CircularDependencyException` when it is a Preference. Build the inner connection with `new`.

#### Removed and moved

| Before | After |
|---|---|
| `Marko\AdminAuth\Entity\RememberToken` | `Marko\Authentication\Database\Entity\RememberToken` |
| `Marko\AdminAuth\Repository\RememberTokenRepository` | `Marko\Authentication\Database\Repository\RememberTokenRepository` |
| `ComponentCollector` bound to `ComponentCollectorInterface` | Bind `DiscoveringComponentCollector`. `ComponentCollector` no longer implements the interface |
| `SmtpMailerFactory::create()` | Inject `MailerInterface` |
| `LoggerFactory::create()`, `StreamLogHandlerFactory::create()` | Inject `LoggerInterface` or `StreamLogHandler` |
| `Marko\RateLimiter\Support\IpAddress` | `Marko\Routing\Http\IpAddress` |
| `ClientIpException::invalidTrustedProxy()` | `Marko\Routing\Exceptions\TrustedProxyException` |
| `CacheKey::schemeFromRequest()` | `Request::scheme()` |
| `RouteDiscovery::discoverInModule()` | None. It always returned an empty array. Use `discoverFromClass($className)` for the routes of a controller |
| `DataMigrator::rollback()` | `Migrator::rollback()`, or `marko db:rollback`. Both undo schema and data migrations |
| `EntityException::jsonColumnNullableMismatch()` | `EntityException::columnNullableMismatch()` |
| `PluginException::cannotInterceptReadonly()` | None. Plugins work on readonly classes |
| `Marko\Filesystem\Exceptions\FileNotFoundException` from `MediaManager::retrieve()` | `Marko\Media\Exceptions\FileNotFoundException` |

## From 0.15 to 0.16

0.16 raises the PHP minimum and tightens many defaults. Settings that used to fall back to something unsafe now fail with an error. 0.16.1 only adds fixes and newer dependencies, including Predis 3.

### Before You Deploy 0.16

- **PHP 8.5.13 or later.** If you upgrade straight to 0.17, go to PHP 8.6 instead.
- **Pest 5**, if your tests use Pest with [`marko/testing`](/docs/packages/testing/).
- **Environment variables that start with `HTTP_`** are refused, because a request header can set them. Rename `HTTP_GUZZLE_TIMEOUT` to `GUZZLE_TIMEOUT` and `HTTP_GUZZLE_CONNECT_TIMEOUT` to `GUZZLE_CONNECT_TIMEOUT`. An `HTTP_` name in `.env`, or one that your config reads through `Env`, now throws.
- **Mail encryption.** `mail.smtp.encryption` must be `ssl`, `tls` or `none`. Anything else throws, including an empty string and `null`. Use `none` for a connection without encryption. `mail.smtp.auth_mode` must be `login` or `plain`.
- **RabbitMQ.** `'tls' => []` now means TLS with certificate checks. Use `'tls' => null` for a broker on the plain port.
- **Log path.** A relative `log.path` starts at the project root. Under PHP-FPM it used to start at `public/`, so delete an old `public/storage/logs` directory, which the web server could serve. A path inside `public/` now throws `InsecureLogPathException` when the first entry is written.
- **RoadRunner.** A new `.rr.yaml` limits request bodies to 16 MB. An existing file is not changed, so add `max_request_size: 16` under `http:`, or delete the file and let `marko rr:serve` write it again. Set `ROADRUNNER_MAX_REQUEST_SIZE` if you accept larger uploads.
- **Sessions.** Stored sessions are converted when they are read. If you roll back to 0.15 afterwards, those users are signed out.
- **Read/write splitting.** With `marko/database-readwrite`, session logins need [`marko/authentication-database`](/docs/packages/authentication-database/) or your own `PrimaryReadScopeInterface` binding, or an `AuthException` is thrown. Run `marko db:migrate` after you install the package: it keeps password reset tokens in its own table.
- **Discovery cache.** Run `marko discovery:cache` again if you use it. A cache from 0.15 keeps the old middleware of your routes.

### Requests and Routes in 0.16

- **Middleware and route guards are inherited.** A controller that extends another one keeps its `#[Can]`, `#[RateLimit]` and `#[RequiresPermission]`. A Preference that overrides an action with its own route attribute keeps the middleware of the original action. To drop one on purpose, add `#[WithoutMiddleware(...)]` to the override.
- **`PUT`, `PATCH` and `DELETE` bodies** over `post_max_size` get a 413, as `POST` bodies already did.
- **Signed URLs.** A request that repeats a signed query parameter in its body gets a 403. Remove the field from the form, or keep the parameter out of the signature.
- **`FileResponse`** sends HTML, SVG, XML and JavaScript files as downloads. Call `withDisposition(ContentDisposition::inline())` to show one in the browser.
- **Page cache.** A request with a query parameter that the action does not declare skips the cache. This includes tracking parameters such as `utm_source`. List a parameter in the `query` argument of `#[Cacheable]` to cache it.
- **Layouts.** A component that renders a sub-slot it does not declare now throws. Pass `markoSlotNonce` to a partial that contains a slot tag and does not receive the parent's variables, for example one included with `only` in Twig.

### Database, Validation and Search in 0.16

- **`orWhere()` next to other conditions**, such as `whereIn()` or `whereNull()`, is now grouped: `(a OR b) AND c`. A query that relied on the old precedence returns fewer rows.
- **Wildcard rules** such as `tags.*` reject an array key that contains a `.` or is `*`.
- **`exists` and `unique`** on a string property compare a number as a string. A boolean never matches.
- **Search pages** past `search.max_offset` (10000 rows) throw a `SearchException`.

### Login and Accounts in 0.16

- **Password reset.** `ResetStatus::InvalidUser` is gone. An unknown user now gives `InvalidToken`. A successful reset also ends the user's other sessions.
- **Two-factor login** is locked after five wrong codes, for 15 minutes at first. The `lockout` settings change this. The package needs a [cache driver](/docs/packages/cache/) that all your servers share.
- **Passkey registration** needs a recent password confirmation. Put `RequirePasswordConfirmationMiddleware` on both registration routes.

### Logs and Development Tools in 0.16

- **Log output.** JSON entries show an object's public properties instead of its class name, dates are ISO-8601 strings, and more keys are redacted. Check anything that parses your logs.
- **Debugbar.** On a development host such as `myapp.test`, add the host to `debugbar.route.allowed_hosts`, or the toolbar does not show. Query bindings and the response preview are off by default. `DEBUGBAR_OPTIONS_DATABASE_WITH_BINDINGS` and `DEBUGBAR_OPTIONS_RESPONSE_PREVIEW` turn them on.
- **`devai:install` and `devai:update`** install intelephense in a script only with `--yes`.
- **The global `marko` command** refuses a project that another user owns or that has world-writable directories. Use the project's `vendor/bin/marko`, or list the project in `MARKO_SAFE_DIRECTORIES`.

### Custom Implementations in 0.16

These matter only if you implement the interface, or build or extend the class yourself:

| Type | Change |
|---|---|
| `PasswordResetTokenRepositoryInterface` | New method `consume()` |
| `PasskeyCredentialRepositoryInterface` | New method `recordUse()` |
| `FailedJobHandlerInterface` | New method `handleUndecodablePayload()` |
| `SessionHandlerInterface` | New method `create_sid()`. Return `SessionIdGenerator::generate()` |
| `LoginThrottleInterface` | `ensureNotLockedOut()`, `recordFailure()` and `clear()` take a last argument `?AuthenticatableInterface $user = null` |
| `TwoFactorManager` | New last argument `CacheInterface $cache` |
| `TwoFactorChallenge` | New last arguments `CacheInterface $cache` and `ClockInterface $clock` |
| `PasskeyRegistration` | New argument `PasswordConfirmationInterface $passwordConfirmation`, after `$clientDataVerifier` |
| `FileSessionHandler`, `DatabaseSessionHandler` | New last argument `SessionIdGenerator $sessionIdGenerator` |
| `LogConfig` | New last argument `ProjectPaths $paths` |
| `RrYamlTemplate::render()` | New last argument `int $maxRequestSize` |

The [0.16.0 release notes](https://github.com/marko-php/marko/releases/tag/0.16.0) list every change.

## From 0.14 to 0.15

Most apps need no code changes. Check these:

- **PostgreSQL migrations run in a transaction**, one for each migration, so a failed one leaves nothing behind. A migration with a statement that PostgreSQL refuses in a transaction, such as `CREATE INDEX CONCURRENTLY`, now fails. So does one that catches a failed statement and goes on. Put [`#[WithoutTransaction]`](/docs/packages/database/#opting-out-with-withouttransaction) on its class.
- **`queue:work` and `schedule:work` reset shared services** between jobs and runs: database connections, the session and the auth guards. A job that returns with an open transaction loses that work. Use `transaction()` in jobs.
- **`Worker` and `ScheduleWorkCommand`** take a new argument, `RequestStateResetter $requestStateResetter`. This matters only if you build or extend them yourself.
- **Plugins on an interface.** The object you inject now also passes `instanceof` for the other interfaces of the class behind the plugin. Check code that relied on `false`, for example `$connection instanceof TransactionInterface` with the debugbar installed.

The [0.15.0 release notes](https://github.com/marko-php/marko/releases/tag/0.15.0) list every change.

## Related Links

- [Release notes](https://github.com/marko-php/marko/releases)
- [Working with Durations](/docs/packages/core/#working-with-durations)
- [Caching](/docs/guides/caching/)
- [Queues](/docs/guides/queues/)
- [Database](/docs/guides/database/)
- [File Storage](/docs/guides/file-storage/)
- [Installation](/docs/getting-started/installation/)

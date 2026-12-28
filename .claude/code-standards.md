# Code Standards

## Auto-fixed by Pre-commit Hook

The following are handled automatically by the pre-commit toolchain (Rector, php-cs-fixer, PHPCS, fix-multiline-params). Do NOT spend time checking or fixing these — focus on the rules below that require judgment:

- Constructor property promotion (Rector)
- Positional arguments, and named arguments on Marko exception calls with two or more arguments (rule 18, Rector `PositionalArgumentsRector`; `composer rector:check` in CI)
- Import organization, unused imports, alphabetization (php-cs-fixer)
- Multiline method signatures with trailing commas (PHPCS + fix-multiline-params)
- String interpolation curly brace removal (php-cs-fixer)
- One check per line in compound conditions, and parenthesized compound ternary conditions with `?` and `:` on their own lines (rule 16, PHPCS Marko sniffs)
- Parentheses around `new` in chains (PHPCS `UselessParentheses`)
- Anonymous class brace placement (php-cs-fixer)
- `@throws` tag consolidation — multiple tags merged to pipe-delimited (php-cs-fixer)
- PSR-12 formatting, blank lines, whitespace (php-cs-fixer)

## Linting Tools

```bash
./vendor/bin/phpcs                        # Check for issues
./vendor/bin/php-cs-fixer fix             # Auto-fix formatting
./vendor/bin/phpcs && ./vendor/bin/php-cs-fixer fix  # Combined
```

## Static Analysis

`composer phpstan` runs PHPStan at level 6 over the `src` directory of every package, with zero errors allowed. `phpstan-paths.php` finds the packages, so a new one is covered from its first pull request.

- Fix the type, not the message. When PHPStan calls a check redundant, first ask whether the PHPDoc promises more than the code can know, such as the shape of a config value.
- Do not remove a runtime check to satisfy PHPStan when it protects against a value PHP itself does not check.
- Use `ignoreErrors` only for something PHPStan cannot understand: one identifier per entry, limited to the files it concerns, with the reason in a comment. Never generate a baseline.

## PHP Version Requirements

- Minimum: PHP 8.6.0
- Use PHP 8.5 features (still valid on 8.6): pipe operator (`|>`), `clone()` with properties, `array_first()`/`array_last()`, closures in constant expressions
- Use PHP 8.6 partial function application (`$this->quote(?)`) for pass-through callbacks, within the limits below

### Prefer `array_find()` / `array_any()` / `array_all()` Over Foreach Loops

```php
// CORRECT — find a single item
return array_find($this->all, fn(Space $space) => $space->id === $id);

// WRONG
foreach ($this->all as $space) {
    if ($space->id === $id) {
        return $space;
    }
}
return null;

// CORRECT — check if any match
return array_any($this->roles, fn ($role) => $role->isSuperAdmin());

// WRONG
foreach ($this->roles as $role) {
    if ($role->isSuperAdmin()) {
        return true;
    }
}
return false;
```

### Prefer Partial Application for Pass-Through Callbacks

A callback that only forwards its one argument to another call is written as a partial (PHP 8.6).

```php
// CORRECT
$quoted = array_map($this->quote(?), $keys);

// WRONG
$quoted = array_map(fn (string $key): string => $this->quote($key), $keys);
```

Write `?`, never `...` in its place. `...` also forwards extra arguments, such as the key `array_all()` passes, so `is_string(...)` throws there. Existing `f(...)` uses stay fine where no extra argument is passed.

Keep the arrow function in these cases:

- The result is negated, compared or combined.
- The other arguments or the receiver are not plain values (calls, array reads, nullable or lazily set properties). A partial evaluates and type-checks them once, when it is created, even if the callback never runs.
- The closure's parameter type differs from the target's, unless a native type or run-time check proves the input. PHPDoc does not count: an internal caller such as `array_map` coerces scalars, so a `TypeError` would become silent coercion.
- The target is `new`, `?->`, `self::` or `parent::` (on 8.6.0 they resolve against the called class), a variable callable (`$callback(?)` checks arity at creation), a call with named arguments (php-cs-fixer breaks the spacing) or a by-reference parameter.

## Naming Conventions

### Classes
- Interfaces: `*Interface` (e.g., `LoggerInterface`)
- Exceptions: `*Exception` (e.g., `BindingConflictException`)
- Attributes: Descriptive name (e.g., `Plugin`, `Observer`, `Get`)
- Abstract classes: `Abstract*` (e.g., `AbstractController`)

### Sibling Modules (Driver Packages)

When creating packages that implement the same interface for different backends, follow [`.claude/sibling-modules.md`](sibling-modules.md).

Key requirements:
- Package naming: `marko/{base}-{driver}`
- Class naming: `{Driver}{Component}` (e.g., `MySqlConnection`, `PgSqlConnection`)
- Identical method names, visibilities, and patterns across all siblings
- **Even single implementations should follow sibling conventions** if future siblings are planned

## Code Structure Rules

### 1. Strict Types Required
Every PHP file: `declare(strict_types=1);`

### 2. Constructor Injection Only
```php
// CORRECT
public function __construct(
    private LoggerInterface $logger,
) {}

// WRONG - service locator
$logger = Container::get(LoggerInterface::class);
```

Queue jobs are the exception: the constructor takes the job's data, and services are type-hinted on `handle()` and `failed()`, where the container passes them in for each run.

### Constructor Parameter Naming
When injecting an interface via constructor, the parameter name MUST be the interface name minus the `Interface` suffix, in camelCase. Never use abbreviated or generic names.

```php
// CORRECT
public function __construct(
    private SpaceMembershipRepositoryInterface $spaceMembershipRepository,
    private ReactionRepositoryInterface $reactionRepository,
    private PublisherInterface $publisher,
    private UserRepositoryInterface $userRepository,
) {}

// WRONG - abbreviated/generic names
public function __construct(
    private SpaceMembershipRepositoryInterface $memberships,
    private ReactionRepositoryInterface $reactions,
    private PublisherInterface $pub,
    private UserRepositoryInterface $users,
) {}
```

### 3. No Dead Code
Remove unused variables, unused constructor dependencies, and unused method parameters. When removing a constructor dependency, update all call sites.

```php
// WRONG - $parser injected but never used
public function __construct(
    private readonly ClassFileParser $parser,
) {}

// CORRECT - remove unused dependency entirely
```

### 4. Readonly (When Appropriate)

**CRITICAL: If ALL promoted properties are readonly, use `readonly class` instead.**
Never write `private readonly` on individual properties when every property is readonly — promote to class level. This is the most commonly missed rule.

```php
// CORRECT - readonly on the class
readonly class UserService
{
    public function __construct(
        private UserRepository $repo,
        private LoggerInterface $logger,
    ) {}
}

// WRONG - all properties readonly but class is not
class UserService
{
    public function __construct(
        private readonly UserRepository $repo,
        private readonly LoggerInterface $logger,
    ) {}
}
```

**Mixed-mutability classes:** Mark immutable properties as `readonly` individually. Only promote to `readonly class` when ALL properties are immutable.

```php
// CORRECT - mixed mutability
class FakeQueue
{
    public array $pushed = [];              // mutable

    public function __construct(
        private readonly string $defaultQueue = 'default',  // immutable
    ) {}
}
```

**Use `readonly class` for:** value objects, DTOs, config objects, stateless services.
**Not for:** entities with mutable state, builders, objects designed to change.

### 5. Asymmetric Visibility (PHP 8.4+)
Prefer `public private(set)` over property hooks or getter methods for simple read-only exposure.

```php
// CORRECT
class Message
{
    public private(set) ?string $subject = null;
    public private(set) array $to = [];
}
```

**Rules:**
- Property hooks with only `get` block indirect modifications (like `$this->array[] = ...`) — use asymmetric visibility instead
- Do NOT replace getter methods with property hooks when the getter satisfies an interface contract or when properties must remain writable (entity hydration)
- **Disabled inspection:** `PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection`

### 6. Avoid Final (Blocks Extensibility)
`final` prevents Preferences from extending classes. Only use when security-critical, and document why.

### 7. Type Declarations Required
All parameters, return types, and properties must have type declarations. **Use the narrowest type possible** — prefer `string` or `string|int` over `mixed`.

```php
// CORRECT
public function get(string $key): null { return null; }

// WRONG - overly broad
public function get(string $key): mixed { return null; }
```

### 8. Typed Constants (PHP 8.3+)
All class constants must have explicit type declarations.

```php
// CORRECT
private const string TEST_KEY = 'marko_health_check';
private const int MAX_RETRIES = 3;
private const array VALID_TYPES = ['json', 'xml'];

// WRONG - untyped constants
private const TEST_KEY = 'marko_health_check';
private const MAX_RETRIES = 3;
```

### 9. Handle All Checked Exceptions
PHP functions that throw checked exceptions (`random_bytes()` → `RandomException`, `json_encode()` → `JsonException`, config getters → `ConfigNotFoundException`) must be handled. Either:
- **Propagate** by declaring `@throws` on the containing method
- **Catch and convert** to a domain-specific exception

**Never silently catch and ignore** — this violates the "loud errors" principle.

```php
// CORRECT - propagate
/**
 * @throws RandomException
 */
public function generateToken(): string {
    return bin2hex(random_bytes(40));
}

// CORRECT - catch and convert to domain exception
public function generateToken(): string {
    try {
        return bin2hex(random_bytes(40));
    } catch (RandomException) {
        throw new TokenException('Failed to generate secure token');
    }
}

// WRONG - silent failure
public function generateUrl(): string {
    try {
        return $this->config->urlPrefix() . '/path';
    } catch (ConfigNotFoundException) {
        return ''; // Violates loud errors!
    }
}
```

### 10. No Deprecated APIs
Always use current API methods. When a method is deprecated, replace it immediately.

```php
// CORRECT
$imagick->clear();

// WRONG - deprecated
$imagick->destroy();
```

### 11. SQL Identifier Validation
Dynamic values used as SQL identifiers (table names, column names) cannot use parameter binding. Validate them against a safe pattern before interpolation.

```php
private const string IDENTIFIER_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

private function assertValidIdentifier(
    string $identifier,
    string $type,
): void {
    if (!preg_match(self::IDENTIFIER_PATTERN, $identifier)) {
        throw SearchException::invalidIdentifier(identifier: $identifier, type: $type);
    }
}
```

Sort directions are typed as `SortDirection` and written into SQL with `SortDirectionConverter::toSql()`, never interpolated from a string.

### 12. Don't Pass Default Values as Arguments
```php
// CORRECT
$user = createTestAdminUser();
$userRepo = createMockUserRepo($user);

// WRONG - passing values that match defaults
$user = createTestAdminUser(1, 'admin@example.com', 'Admin');
$userRepo = createMockUserRepo(null, []);
```

### 13. No Magic Methods
Avoid `__get`, `__set`, `__call`, `__callStatic`. Be explicit.

### 14. No Traits
Use explicit composition instead. Traits hide where behavior comes from.

```php
// WRONG
class UserService { use LoggingTrait; }

// CORRECT
class UserService
{
    public function __construct(
        private Logger $logger,
    ) {}
}
```

### 15. Use #[\NoDiscard] for Important Returns
```php
#[\NoDiscard]
public function validate(): ValidationResult
{
    // Return value should not be ignored
}
```

### 16. One Check Per Line in Compound Conditions
When `&&` or `||` joins two or more checks, put each check on its own line, with the operator leading each continuation line. This applies to `return` statements, assignments, arrow functions and `if` conditions, in source code and in documentation examples alike.

```php
// WRONG
return $user !== null && $user->getAuthIdentifier() === $post->authorId;

if ($stock === null || $stock->available < $quantity) {

// CORRECT
return $user !== null
    && $user->getAuthIdentifier() === $post->authorId;

if (
    $stock === null
    || $stock->available < $quantity
) {
```

A ternary is the exception. When its condition has more than one check, wrap the whole condition in parentheses and keep it on one line, then put `?` and `:` each on their own line, so the two possible results stand out. A ternary with a single-check condition stays on one line.

```php
// WRONG
return $userAgent === null || $userAgent === '' ? null : mb_substr($userAgent, 0, 255);

return $userAgent === null
    || $userAgent === ''
    ? null
    : mb_substr($userAgent, 0, 255);

// CORRECT
return ($userAgent === null || $userAgent === '')
    ? null
    : mb_substr($userAgent, 0, 255);
```

### 17. One Way to Do Something
A public API has one form. Don't add a second way to do what an existing method, attribute, option or return shape already does. If the existing way falls short, improve it, or replace it: deprecate the old form and remove it at the next breaking release. See "One Way to Do Something" in `.claude/architecture.md` for the test to apply.

```php
// WRONG - two return shapes for one job
return [$price, 10.0, $currency];   // every argument, in order
return ['discount' => 10.0];        // or only the changed ones, by name

// CORRECT - one shape
return [$price, 10.0, $currency];
```

### 18. Arguments Are Passed by Position
Pass arguments by position, in the order of the signature. A name is written in three places:

- **Attributes:** `#[Plugin(target: PriceCalculator::class)]`
- **After a skipped optional parameter,** where PHP requires it: `new Column('email', 'varchar', unique: true)`. The arguments before the gap are positional.
- **A Marko exception call with two or more arguments:** constructing one (`new`), or calling a static method on one through its class name, `self::` or `parent::`. Every argument is named, because `message`, `context` and `suggestion` are same-typed strings and nothing else catches a swap. With one argument the call is positional. A Marko exception is a class that implements `DetailedExceptionInterface`, or a throwable with both `getContext()` and `getSuggestion()`. A class whose constructor takes both a `context` and a `suggestion` (such as `UnsupportedFeature`, which carries an exception's texts) is constructed the same way.

```php
// CORRECT
$manifest = $parser->parse($path, $source);
throw BindingConflictException::multipleBindings(interface: $interface, modules: $modules);

// WRONG - named with nothing skipped
$manifest = $parser->parse(path: $path, source: $source);
```

Don't name an argument of an ordinary method unless a parameter before it is skipped: PHP matches the name against the method that actually runs, and a Preference, subclass or third-party driver may have renamed the parameter. For the same reason a call on `static` (`new static(...)`, `static::make(...)`) is never given names, and inside a Marko exception it is left exactly as written: at runtime `static` may be a subclass with other parameter names.

You don't apply this by hand. `PositionalArgumentsRector` (`tools/rector/src`) rewrites calls in the pre-commit hook, and `composer rector:check` fails the CI `Lint` job when the rule would change a file under `packages/`.

The rule leaves a call as written when it cannot rewrite it safely, and CI cannot see those calls, so write them in the right form yourself:

- It cannot tell what is being called: an untyped receiver (a Pest `$this->property`, a value from `$container->get()`), a dynamic name, a method handled by `__call`, or a type whose classes disagree on the signature.
- The call uses argument unpacking or partial application, or a variadic parameter collects the named argument.
- Putting the arguments in signature order would change the order in which they are evaluated (an argument is a call or an interpolated string). Write such a call in signature order to begin with.

After you change a signature, or make a class a Marko exception, run `composer rector` once: the hook only rewrites the files you stage, not the callers in other files, and CI checks them all.

Parameter names are still part of the public API, because callers outside Marko may pass by name. Don't rename a parameter of a public or protected method outside a breaking release.

## Compatibility (What a Change May Break)

`packages/docs-markdown/docs/guides/compatibility.md` is the promise Marko makes to apps and modules from 1.0.0 on. These are the rules it puts on a change. Before 1.0.0 a breaking change is still allowed, but its pull request carries the `breaking` label and a "Breaking changes" section that says what to do, which the upgrade page is written from.

### What Is Breaking
Any of these can stop an app, a Preference, a plugin or a third-party driver from working, so it waits for a breaking release:

- Removing or renaming a public or protected class, interface, method, property or constant.
- Changing the signature of an existing public or protected method: a parameter's type, name or order, the return type, **or adding a parameter, even an optional one**. A Preference that overrides the method no longer matches it, and a before plugin that returns the argument list returns too few. A constructor is the exception: a new optional parameter at its end is fine.
- Adding a method to an existing interface. Every implementer would have to add it.
- Changing what a public or protected method does in a way an app can observe, documented or not. Fixing a bug is not breaking: a bug contradicts the docs, or fails where the signature and docblock say it works.
- Turning something Marko accepts today into an error.
- Renaming or removing a config key, a `module.php` key, a CLI command or option, an attribute parameter, an event, or the exception class thrown for a failure.
- Changing the format of stored data (queue payloads, sessions, cache entries, encrypted values) so that the next release cannot read what this one wrote.

### What to Do Instead
- **Add next to the old.** Write a new method or class that does the job the better way, and deprecate the old one. The old one keeps working until the next breaking release removes it.
- **A new method an interface needs** goes into a small interface of its own with that one capability. The base package checks for it once. The next breaking release folds it into the main interface.
- **A mistake Marko accepts today** is reported as a deprecation first, and becomes an error in the next breaking release.

### How to Deprecate
- A method, function or class constant gets PHP's attribute: `#[\Deprecated(message: 'use PostRepository::findPublished() instead', since: '1.3.0')]`.
- Anything the attribute cannot mark (a class, a config key, a `module.php` key, a CLI option) raises the deprecation where it is used: `trigger_error('Config key "cache.ttl" is deprecated since 1.3.0, use "cache.default_ttl" instead', E_USER_DEPRECATED);`.
- The message names the replacement. Never raise a deprecation with `@`: a suppressed one is not written to `storage/deprecations.log`, which is where apps and the upgrade assistant look.
- Marko's own code must not call what it has deprecated (rule 10).

### The Check That Enforces It
`composer api:check -- origin/develop` lists the breaking changes a branch makes to the public and protected API of `packages/*/src`, and the `API compatibility` workflow runs the same check on every pull request. It fails unless the pull request is marked as breaking (`!` in the title, a `BREAKING CHANGE:` footer, or the `breaking` label). Run it before opening a pull request that touches a signature.

- **It sees:** removed or renamed class-likes and members, changed kinds, `final`, `abstract`, `static` and `readonly` changes, visibility changes in either direction, lost parents and interfaces, every method signature change, changed property and constant types, and members added to an interface.
- **It cannot see:** behaviour, the values of defaults and constants, config keys, `module.php` keys, CLI commands and options, events, templates, and stored data formats. Those rules above still depend on the author and the reviewer.
- A class or member tagged `@internal` is not checked.

### Testing a Deprecation
`phpunit.xml` fails the run on a deprecation that reaches PHPUnit, so a test that exercises deprecated code captures it with a handler of its own and asserts on the message:

```php
it('reports the old key as deprecated', function (): void {
    $messages = [];
    set_error_handler(
        function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        },
        E_USER_DEPRECATED | E_DEPRECATED,
    );

    try {
        $ttl = new CacheSettings(['cache.ttl' => 60])->defaultTtl();
    } finally {
        restore_error_handler();
    }

    expect($ttl)->toBe(60)
        ->and($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('cache.default_ttl');
});
```

Restore the handler in `finally`, so a failing test does not leave it installed for the next one.

## Attribute Standards

Attributes on classes, methods and properties go on their own line above the target. Stack multiple attributes vertically:
```php
#[Get('/posts/{id}')]
#[Middleware(AuthMiddleware::class)]
public function show(int $id): Response {}
```

Attributes on parameters, including promoted constructor properties, go on the same line as the parameter, so each parameter stays on one line:
```php
public function validateCredentials(
    AuthenticatableInterface $user,
    #[SensitiveParameter] array $credentials,
): bool {}

public function __construct(
    private string $host,
    #[SensitiveParameter] private ?string $password = null,
) {}
```

## Exception Standards (Loud Errors)

All Marko exceptions extend `MarkoException` with three named parameters:

```php
class BindingConflictException extends MarkoException
{
    public static function multipleBindings(
        string $interface,
        array $modules,
    ): self {
        $moduleList = implode(', ', $modules);

        return new self(
            message: "Multiple modules bind the same interface '$interface': $moduleList",
            context: "While loading module bindings for '$interface'",
            suggestion: 'Resolve the conflict by binding the interface in a higher-priority module (app/ overrides modules/ overrides vendor/), or remove the duplicate binding',
        );
    }
}
```

| Parameter    | Purpose                                   |
|--------------|-------------------------------------------|
| `message`    | What went wrong (specific, actionable)    |
| `context`    | Where it happened (help locate the issue) |
| `suggestion` | How to fix it (guide toward the solution) |

Use static factory methods for common cases. Include variable values in messages. A call that constructs a Marko exception, or calls its static factory, with two or more arguments names every argument (rule 18); with one argument it is positional.

An exception that must extend another class (for example `JsonException`) implements `Marko\Core\Exceptions\DetailedExceptionInterface` with `getContext()` and `getSuggestion()`, so the error page, error reports and logs still show both texts.

### Driver Capability (Unsupported Features)

When a driver cannot do something its interface declares, follow four rules:

1. **Keep the method in the base interface** when it is part of what the abstraction promises and most drivers can do it.
2. **Default: throw loudly** through the standard type, naming the feature and the driver, with a suggestion.
3. **A no-op is allowed only when the method's promise still holds** (for example `SyncQueue::pop()` returns `null` because nothing is ever queued, or SQLite has no row locks because a write already locks the database). Document it in the driver's docblock and docs page. The one named carve-out: a development driver whose purpose is inline execution (the sync queue) may run delayed work immediately, documented the same way. Anything else that breaks a method's promise throws.
4. **Add a capability check only when callers must choose a path before calling** (precedent: `ConnectionInterface::supportsReturning()`).

The standard type is `Marko\Core\Exceptions\UnsupportedFeatureExceptionInterface`, with `getFeature()`, `getDriver()`, `getContext()` and `getSuggestion()`. Packages with no base exception type throw `UnsupportedFeatureException::forDriver()`:

```php
throw UnsupportedFeatureException::forDriver(
    feature: 'Object containment in whereJsonContains()',
    driver: 'SQLite',
    suggestion: 'Use a scalar or list needle, or switch to the MySQL or PostgreSQL driver',
);
```

Where callers catch the package exception type, add `Unsupported{Thing}FeatureException extends {Thing}Exception implements UnsupportedFeatureExceptionInterface`. The existing static factory stays and its return type becomes the subclass:

```php
class UnsupportedMigrationFeatureException extends MigrationException implements UnsupportedFeatureExceptionInterface
{
    public function __construct(
        private readonly UnsupportedFeature $unsupportedFeature,
    ) {
        parent::__construct(
            message: $unsupportedFeature->message(),
            context: $unsupportedFeature->context(),
            suggestion: $unsupportedFeature->suggestion,
        );
    }

    public function getFeature(): string
    {
        return $this->unsupportedFeature->feature;
    }

    public function getDriver(): string
    {
        return $this->unsupportedFeature->driver;
    }
}
```

`tests/UnsupportedFeatureStandardTest.php` enforces this: a hand-written "unsupported" or "not supported" factory that does not return a type implementing the interface fails CI. If the exception is not driver capability (input validation, an environment requirement), add an allowlist entry with a reason in that test.

## Documentation Standards

### When to Document
- Public API methods on interfaces
- Complex algorithms, non-obvious design decisions
- **Do NOT document**: self-explanatory code, obvious getters/setters

### @throws Tags (Required)
**Every method that contains a `throw` statement or calls a method that throws MUST have a `@throws` tag.** This is the most commonly missed rule.

```php
// CORRECT
/**
 * @throws ContainerExceptionInterface|EventException
 */
private function discoverObservers(): void
{
    $observerDiscovery = $this->container->get(ObserverDiscovery::class);
    $observers = $observerDiscovery->discover($this->modules);
}
```

**Rules:**
- Always `use`-import exception classes and reference them by simple name — never use FQCNs (e.g. `\Marko\Config\Exceptions\ConfigNotFoundException`) in `@throws` tags
- Use pipe operator (`|`) to combine multiple exceptions on one line
- Document ALL thrown exceptions, including those from called methods if not caught
- When calling interface methods, use the exception types declared by the interface
- Private methods that throw should also be documented if the exception propagates
- **Test files are exempt** from `@throws` requirements
- **Applies to ALL classes** — fakes, services, helpers, not just interfaces

> After writing any method, scan it for `throw` keywords and method calls that propagate exceptions, and add the `@throws` PHPDoc block.

## Git Hooks

The pre-commit hook (`.githooks/pre-commit`) runs: Rector → fix-multiline-params → PHP-CS-Fixer → PHPCBF → PHP-CS-Fixer → PHPCS.

If Rector itself fails (a staged file it cannot parse, a broken `rector.php`), the hook stops the commit and shows Rector's output; nothing is re-staged. Fix the file, or add a file with a deliberate syntax error to `withSkip` in `rector.php`.

The hook is installed automatically by `composer install` (and `composer update`): `tools/install-git-hooks.php` sets `core.hooksPath` to `.githooks`. Worktrees share the main repository's git config, so one install covers every checkout. The installer leaves a custom `core.hooksPath` alone and prints a warning, and skips quietly outside a git checkout or when git cannot run.

Config files: `rector.php`, `.php-cs-fixer.php`, `phpcs.xml`, `tools/fix-multiline-params.php`, `tools/phpcs/Marko`

## Configuration Standards

### Defaults Belong in Config Files
Default values must be defined in config files (`config/*.php`), not hardcoded in code.

```php
// config/blog.php
return [
    'posts_per_page' => 10,
    'site_name' => 'My Blog',
];
```

### No Fallback Parameters
Config getters throw `ConfigNotFoundException` when keys are missing. Never pass fallback parameters.

```php
// CORRECT
return $this->config->getInt('blog.posts_per_page');

// WRONG - hardcoded fallback
return $this->config->getInt('blog.posts_per_page', 10);
```

### Typed Config Objects for Plain Reads
When code only reads values from one config section, describe the section as a `#[ConfigSection('name')]` class with typed constructor parameters and inject it, instead of calling `ConfigRepositoryInterface` key by key. A missing key or a wrong type then stops the boot.

```php
// CORRECT
#[ConfigSection('blog')]
readonly class BlogConfig
{
    public function __construct(
        public int $postsPerPage,
    ) {}
}
```

A config class that only holds the settings of its own section is a section class with public properties, never getters around one section. A class that has to work something out when asked keeps methods: a lookup by name (`MailConfig::driverConfig($driver)`), another service (`CacheConfig::path()` needs `ProjectPaths`), another package's section (`PageCacheConfig::bypassCookies()` reads the session section), or a check that can only run on use (`TwoFactorConfig::issuer()`). Test: "Can I fill in every property from this one config file, without asking anything else?" If so, it is a section class. A check for a value that is wrong on any machine goes in the constructor (`PaginationConfig` refuses a `max_per_page` below 1), and a method that only works on the class's own settings and an argument is fine (`PaginationConfig::clampPerPage()`).

Keep a check that only matters when a feature is used where the value is used, not in the section class: an empty `ENCRYPTION_KEY` must not stop an app that never encrypts. Use `ConfigRepositoryInterface` for scoped (multi-tenant) values, since a section object holds one value per key. Give a section parameter no default: the default belongs in the config file.

### Environment Variables in Config Files Only
`$_ENV` should only be referenced in `config/*.php` files, never in application code.

In config files, read environment variables through `Marko\Config\Env`, never with casts or `filter_var()`. The global `env()` helper no longer exists (removed in 0.9.0). `Env` throws `ConfigException` naming the variable when a value doesn't parse, so a typo fails the boot instead of becoming `0`, `false` or `true`.

```php
// CORRECT
'default_ttl' => Env::int('PAGE_CACHE_TTL', 3600, Range::atLeast(0)),
'cookie_secure' => Env::bool('MERCURE_COOKIE_SECURE', true),

// WRONG - 'abc' becomes 0, 'ture' becomes false, silently
'default_ttl' => (int) ($_ENV['PAGE_CACHE_TTL'] ?? 3600),
'cookie_secure' => filter_var($_ENV['MERCURE_COOKIE_SECURE'] ?? 'true', FILTER_VALIDATE_BOOL),
```

## Latte Template Standards

Templates are pure presentation. Keep them clean, minimal, and consistent.

- **No useless comments** — the filename says what the template is
- **Use `n:if`** for single-element conditionals instead of `{if}...{/if}` blocks
- **Prefer dual `n:if`** over `{if}/{else}` blocks for simple either/or
- **Combine defaults** on one line: `{default $a = null, $b = null}`
- **Use PHP truthiness** for cleaner conditions: `n:if="!$currentDepth"` not `n:if="$currentDepth === 0"`
- **No variable extraction** — inline expressions, don't extract to `{var}`
- **Remove dead variables** — if declared in `{default}` but never used, delete it
- **Consistent style** — don't mix `{if}` blocks and `n:if` in the same template

## Package README Standards

A package README is short and links to the package's docs page, which holds the full documentation. Every package must have a README.md with these sections (see `docs/DOCS-STANDARDS.md`):

| Section               | Purpose                                                    |
|-----------------------|------------------------------------------------------------|
| **Title + One-Liner** | What it does + practical benefit                           |
| **Installation**      | Composer command                                           |
| **Quick Example**     | One short snippet showing the core idea                    |
| **Documentation**     | Link to `https://marko.build/docs/packages/{name}/`        |

### Interface vs Implementation Packages

**Interface packages** (e.g., `marko/errors`): Describe what it defines, note it has no implementation, show type-hinting.

**Implementation packages** (e.g., `marko/errors-simple`): Describe what it does, explain concrete benefit, show it works automatically.

### Guidelines

- State the benefit upfront in the one-liner
- Show the common case ("just works") in the Quick Example
- Keep prose minimal — let code speak
- Follow full code standards in examples
- Usage, customization and API reference belong on the docs page

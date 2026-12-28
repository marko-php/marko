# Marko Framework Core Guidelines

## Strict Types
Every PHP file must declare `declare(strict_types=1);`.

## Constructor Property Promotion
Use constructor property promotion always. Avoid traditional property + assignment patterns.

## No Final Classes
Marko's Preferences system requires extensibility. Do not mark classes as `final`.

## No Magic Methods
Avoid `__get`, `__set`, `__call`. Be explicit.

## Type Declarations
All parameters, return types, and properties require type declarations. Use the narrowest type.

## Loud Errors
All exceptions extend `MarkoException` and take a `message`, a `context`, and a `suggestion`. Pass them by name (`message:`, `context:`, `suggestion:`): three strings in a row are easy to swap. Other calls pass their arguments by position. An exception that must extend another class implements `DetailedExceptionInterface` (`getContext()`, `getSuggestion()`) instead.

## Unsupported Features
A driver that cannot do what its interface declares throws `UnsupportedFeatureException::forDriver()` (or a package subclass implementing `UnsupportedFeatureExceptionInterface`), naming feature, driver and a suggestion. A silent no-op is allowed only when the method's promise still holds, and it is documented.

## No Traits
Use explicit constructor composition instead; traits hide where behavior comes from.

## Interface Over Driver
Depend on the interface package (e.g. `marko/log`), never the driver (e.g. `marko/log-file`); the app chooses the driver by installing its package.

## Bind Interfaces, Prefer Classes
Bind an interface to its implementation under `bindings` in `module.php`; replace a class with `#[Preference]`. A Preference on an interface throws. Use `fallbacks` only for a package's backup implementation, which any binding replaces.

## Constructor Values in module.php
Set a scalar, or one parameter's implementation, under `arguments` in `module.php`; do not write a closure binding that calls `new`.

## Constructor Injection Only
Inject all dependencies via constructor; never call `Container::get()` in app code (service locator anti-pattern).

## Config Is the Source of Truth
Defaults live in `config/*.php`; config getters throw `ConfigNotFoundException` — no fallback parameter. Reference `$_ENV` only inside config files. For plain reads of one section, prefer a `#[ConfigSection('name')]` class with typed constructor parameters over key-by-key reads, with public properties and no getters; a class that looks up by name (`MailConfig::driverConfig()`) or needs a service or another section keeps methods.

## JSON for Clients
Marko writes dates in JSON responses, Inertia props, events, broadcasts, webhooks and HTTP client bodies as RFC 3339 strings, and URIs as their string. Encode JSON for a client yourself with `JsonEncoder::encode()` (`Marko\Core\Support`); use `json_encode()` only for JSON the app reads back itself.

`JsonEncoder` throws `UnencodableValueException` (a `JsonException`) for an object JSON would write as `{}` although it can hold data, such as a closure, a generator, an exception or a class whose properties are all private. Call the closure, use `iterator_to_array()`, or implement `JsonSerializable`.

Mark a public property that must stay out of JSON with `#[Hidden]` (`Marko\Core\Attributes`). Entities honour it everywhere. For your own object, `JsonEncoder` honours it as it is; plain `json_encode()` needs `jsonSerialize()` to return `HiddenProperties::omit($this)`.

## Formatting and Linting
The LSP and formatter enforce import ordering, PSR-12, multiline signatures, and similar rules automatically — you need not police them.

## Deeper Documentation
For "how X works" depth (DI resolution, plugin order, route rules, scoped-config cascade), call the `search_docs` MCP tool — it indexes the full framework docs.

## Upgrading Marko
To upgrade Marko, use the `upgrade-marko` skill, and read the notes with the `upgrade_guide` MCP tool before Composer runs.

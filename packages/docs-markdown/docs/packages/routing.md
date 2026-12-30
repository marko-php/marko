---
title: marko/routing
description: Attribute-based routing with automatic conflict detection — define routes on controller methods, not in separate files.
---

Routes live on the methods they handle. Conflicts are caught at boot time with clear error messages. Override vendor routes cleanly via [Preferences](/docs/packages/core/), or disable them explicitly with `#[DisableRoute]`.

## Installation

```bash
composer require marko/routing
```

## Configuration

`url` is the base URL used for absolute URLs from the [URL generator](#named-routes-and-url-generation). It reads `APP_URL`. `signing` holds the key for [signed URLs](#signed-urls). `file_offload` hands [file responses](#file-and-streamed-responses) to the web server; it is off unless you set it. `trusted_proxies` and `trusted_proxy_headers` tell the app which proxies in front of it to believe, see [Behind a Proxy](#behind-a-proxy). `error_reporters` names the classes that receive every unexpected exception, see [Reporting and rendering unexpected exceptions](#reporting-and-rendering-unexpected-exceptions):

```php title="config/routing.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'url' => Env::string('APP_URL', ''),
    'signing' => [
        'key' => Env::string('URL_SIGNING_KEY', ''),                   // required to sign or validate; at least 32 bytes
        'previous_keys' => Env::list('URL_SIGNING_PREVIOUS_KEYS', []), // retired keys that still validate
        'ignored_parameters' => [],                                    // query parameters left out of the signature
    ],
    'file_offload' => [
        'header' => Env::string('ROUTING_FILE_OFFLOAD_HEADER', ''), // 'X-Sendfile', 'X-Accel-Redirect' or '' (off)
        'prefix_map' => [], // local path prefix => server path prefix
    ],
    'trusted_proxies' => Env::list('ROUTING_TRUSTED_PROXIES', []),                       // addresses, ranges or '*'; empty trusts no proxy
    'trusted_proxy_headers' => Env::string('ROUTING_TRUSTED_PROXY_HEADERS', 'x-forwarded'), // 'x-forwarded' or 'forwarded'
    // 'error_reporters' => ['sentry' => SentryReporter::class], // name => ErrorReporterInterface class; no default
];
```

```bash title=".env"
APP_URL=https://example.com
# Generate with: marko routing:signing-key --write
URL_SIGNING_KEY=
# Comma-separated, e.g. 10.0.0.1,172.16.0.0/12
ROUTING_TRUSTED_PROXIES=
```

The base URL is never guessed from the request's `Host` header: that header is client-controlled, and it does not exist in CLI commands or queue jobs.

`APP_URL` must start with `http://` or `https://`, followed by a host. A port and a path are allowed, a query or a `#fragment` is not. Any other value, such as `example.com` or `localhost:8000`, throws an `InvalidBaseUrlException` when Marko builds an absolute URL or signs a relative one. An empty value means that no base URL is configured.

## Usage

### Defining Routes

Add route attributes to controller methods:

```php title="app/catalog/src/Controller/ProductController.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

class ProductController
{
    #[Get('/products')]
    public function index(): Response
    {
        return new Response('Product list');
    }

    #[Get('/products/{id}')]
    public function show(
        int $id,
    ): Response {
        return new Response("Product $id");
    }

    #[Post('/products')]
    public function store(): Response
    {
        return new Response('Created', 201);
    }
}
```

An action may return a `Response`. It may also return a string, which is sent as it is, or an array, which is sent as JSON. If it returns nothing, the response is empty. The router throws a `RouteException` for an object it cannot turn into a response, such as a paginator: return its data instead, with `$paginator->toArray()`.

### Binding Request Input

Controller method arguments are bound from the route path, a `Request` type hint, and the container (for class and interface types). A [parameter attribute](#parameter-attributes) such as `#[CurrentUser]` can supply a value first. Request input --- the query string and the body --- reaches a parameter only when it opts in with an attribute:

| Attribute | Reads from |
|---|---|
| `#[FromQuery]` | The query string |
| `#[FromBody]` | The JSON body for JSON requests, form data otherwise. Never the query string |
| `#[FromInput]` | The body, falling back to the query string (the same lookup as `Request::input()`) |

```php
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\FromQuery;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;

#[Get('/shows/{id}/export')]
public function export(
    int $id,                                  // route path
    #[FromQuery] bool $includeDeleted = false, // ?includeDeleted=1
    #[FromQuery('per_page')] int $perPage = 25, // read a differently named key
): Response {
    // ...
}

#[Post('/shows')]
public function store(#[FromBody] string $title): Response
{
    // ...
}
```

A parameter without an attribute keeps its default value even when the request carries a field of the same name, so `?includeDeleted=1` cannot switch on an option the controller never exposed. A required scalar that is neither a route parameter nor attributed is a programming error: the router throws `RouteException` naming the parameter.

Values are converted strictly to the declared type. `int` and `float` use `FILTER_VALIDATE_INT` and `FILTER_VALIDATE_FLOAT`; `bool` uses `FILTER_VALIDATE_BOOL`, so `"1"`, `"true"`, `"on"` and `"yes"` are `true` and `"0"`, `"false"`, `"off"` and `"no"` are `false`; `string` and `array` accept only strings (or JSON numbers) and arrays. A value that does not fit --- `?page=abc` for an `int`, `?name[]=x` for a `string` --- is answered with a `400` (`HttpException::badRequest()`), never a `TypeError`. Route path values are converted the same way, so `/shows/abc` for `int $id` is a `400` too. A required attributed parameter the request does not carry is a `400` via `InvalidRouteParameterException`; an optional one keeps its default.

A backed enum is bound too. The raw value is converted to the enum's backing type with the same rules, then matched with `tryFrom()`:

```php
enum OrderStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

#[Get('/orders')]
public function index(
    #[FromQuery] OrderStatus $status = OrderStatus::Draft,
): Response {
    // ?status=published gives OrderStatus::Published
}
```

A value that is not a case, or does not fit the backing type, is a `400` that lists the allowed values: `Invalid value for parameter 'status': expected one of: draft, published`. A pure enum has no value to match, so it cannot be bound: the router throws `RouteException`, suggesting a string or int backing type.

### Parameter Attributes

An attribute that implements `ResolvesParameterInterface` supplies the value of the controller parameter it is on. The router asks it first, before the `Request` type hint, the input attributes, the route parameters and the container, so it also wins over a route parameter of the same name. `#[CurrentUser]` in [marko/authentication](/docs/packages/authentication/#the-current-user-in-controllers) is one: it hands the action the logged-in user. `#[BindEntity]` in [marko/database](/docs/packages/database/#entities-from-route-parameters) is another: it hands the action the entity that a route parameter names.

```php title="app/web/src/Routing/Tenant.php"
<?php

declare(strict_types=1);

namespace App\Web\Routing;

use App\Web\Tenant\TenantContext;
use App\Web\Tenant\TenantResolver;
use Attribute;
use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Attributes\ResolvesParameterInterface;
use Marko\Routing\Exceptions\RouteException;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionParameter;

#[Attribute(Attribute::TARGET_PARAMETER)]
readonly class Tenant implements ResolvesParameterInterface
{
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void {
        if ($parameter->getType()?->getName() !== TenantContext::class) {
            throw RouteException::invalidParameterAttribute(
                parameter: $parameter,
                attribute: self::class,
                reason: 'the parameter is not a TenantContext',
                suggestion: 'Declare the parameter as TenantContext',
                route: $route,
            );
        }
    }

    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): TenantContext {
        return $container->get(TenantResolver::class)->forRequest($request);
    }
}
```

```php
#[Get('/dashboard')]
public function dashboard(#[Tenant] TenantContext $tenant): Response
{
    // ...
}
```

`resolve()` gets the parameter, the raw route values keyed by name, the request and the container. What it returns is passed to the action as it is: the router does not convert it to the parameter's type and does not apply the parameter's default or `null`. Whatever it throws reaches the caller, so throw an `HttpException` for an answer such as a `404`.

`validate()` runs for every route, with the final controller and action, when routes are discovered: on a live boot and when `discovery:cache` compiles the cache. A boot from the cache does not run it again, and a route you add by hand never runs it, so `resolve()` must not rely on it. Report a misuse with `RouteException::invalidParameterAttribute()`.

Two more checks run at the same time. A parameter that has more than one attribute supplying its value (two parameter attributes, or one with `#[FromQuery]`, `#[FromBody]` or `#[FromInput]`) throws `RouteException`. A parameter of a routed action whose attribute class does not exist stops the boot too: PHP would otherwise ignore the attribute and bind the parameter without it. The same goes for a class that an argument of the attribute needs, such as `RouteNames::REPORTS`.

PHP does not inherit parameter attributes. An action overridden in a `#[Preference]` class must repeat the attribute on its own parameter, also with `#[InheritRoute]`, and `validate()` runs against the overriding action.

Forgetting the attribute throws a `RouteException` when routes are discovered. The check compares parameters by position, so an override may rename them. It looks at every parent class that declares the action, but not at private methods. A parameter that carries another attribute that implements `ResolvesParameterInterface` passes: that is a choice to take the value from somewhere else. `#[FromQuery]`, `#[FromBody]` and `#[FromInput]` do not count.

### Available Methods

```php
#[Get('/path')]
#[Post('/path')]
#[Put('/path')]
#[Patch('/path')]
#[Delete('/path')]
#[Head('/path')]
#[Options('/path')]
```

You rarely need `#[Head]` or `#[Options]` --- the router answers both automatically (see [HEAD and OPTIONS](#head-and-options)). Declare them only when a route needs custom behaviour.

### Route Parameters

A `{name}` placeholder matches one path segment (anything except `/`). Two variants change what it matches:

| Placeholder | Matches | Example |
|---|---|---|
| `{id}` | One segment | `/shows/{id}` matches `/shows/42` and `/shows/abc` |
| `{id:\d+}` | A value matching the regex | `/shows/{id:\d+}` matches `/shows/42`, not `/shows/abc` |
| `{path*}` | The rest of the path, slashes included | `/docs/{path*}` matches `/docs/guides/routing` with `path` = `guides/routing` |

```php title="DocsController.php"
#[Get('/shows/{id:\d+}')]
public function show(int $id): Response { /* ... */ }

#[Get('/archive/{year:\d{4}}/{slug:[a-z0-9-]+}')]
public function archived(
    int $year,
    string $slug,
): Response { /* ... */ }

#[Get('/docs/{path*}')]
public function page(string $path): Response { /* ... */ }
```

A value that fails a constraint doesn't match the route, so the router tries the next route (and answers 404 if none matches). Constraints are PCRE patterns without delimiters. Use non-capturing groups such as `{format:(?:json|xml)}`. A catch-all needs at least one character, so `/docs/{path*}` doesn't match `/docs`; add a separate `#[Get('/docs')]` route for that.

These mistakes fail at boot with a `RouteException` that names the path:

- an invalid regex (`{id:[0-9}`)
- a capturing group in a constraint (`{id:(\d+)}`)
- a catch-all that is not the whole final segment (`/docs/{path*}/edit`, `/files/v-{path*}`)
- a parameter name that is not an identifier, or the same name used twice in one path

### Parameter Values and Filesystem Paths

The router matches the raw, still-encoded request path and URL-decodes each parameter value afterwards. That means `%2F` passes a segment pattern like `{file}` and only becomes `/` once decoded, and a web server that passes the path through unnormalised (nginx's `$request_uri`, `curl --path-as-is`) can deliver literal `../` segments. To stop those values from walking a filesystem path, a route doesn't match when a decoded value breaks these rules:

| Parameter | Rejected after decoding |
|---|---|
| `{name}` and `{name:regex}` | a `/` (including `%2F`), a value that is exactly `.` or `..`, a NUL byte |
| `{path*}` | a `.` or `..` segment (`a/../b`, `./a`, `%2E%2E/x`), a NUL byte |

A rejected value is treated like a failed constraint: the router tries the next route and answers 404 if none matches. Dots inside a value are fine (`report.pdf`, `.env`, `v1..2`, `.well-known/x`). A catch-all may contain `/` by design --- spanning segments is what it is for --- so `/assets/{path*}` still matches `/assets/css/app.css` (and `/assets/css%2Fapp.css`) with `path` = `css/app.css`. A value that needs a `/` must use a catch-all.

These checks keep values from climbing out of a directory, but they don't make a value a safe filename on their own. When a parameter becomes part of a filesystem path, join it with `SafePath::join()`, which normalises the path and refuses anything that escapes the base directory:

```php title="AssetController.php"
use Marko\Routing\Attributes\Get;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\File\LocalFileSource;
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\Request;
use Marko\Routing\SafePath;

#[Get('/assets/{path*}')]
public function show(
    Request $request,
    string $path,
): FileResponse
{
    $file = SafePath::join('/var/www/app/public/assets', $path);

    if (!is_file($file)) {
        throw HttpException::notFound();
    }

    return FileResponse::fromSource($request, new LocalFileSource($file));
}
```

`SafePath::join($base, $relative)` drops empty and `.` segments and resolves `..` against the segments before it, so `css/../app.css` becomes `<base>/app.css`. It throws `UnsafePathException` when `$relative` is absolute, contains a NUL byte or climbs above `$base`. The exception implements `HttpExceptionInterface` and renders as a `404` with `{"message": "Not Found"}`; the rejected path is only in the exception message, for your logs. The check is lexical and never touches the filesystem, so a symlink inside the base directory can still point outside it.

### Route Precedence

Which route handles a URL never depends on registration order, module order or file layout. For each HTTP method the router tries routes in this order:

1. **Static paths** (no parameters), matched by exact lookup. `/shows/live` always beats `/shows/{id}`.
2. **Catch-all paths come last.** A route with `{path*}` is tried only after every other dynamic route.
3. **Dynamic paths with more static segments.** `/a/{x}/c` (2 static segments) beats `/a/{x}/{y}` (1).
4. **More constrained parameters.** At equal static segments, `/shows/{id:\d+}` is tried before `/shows/{slug}`, so `/shows/42` reaches the first and `/shows/the-wire` falls through to the second.
5. **Dynamic paths with a longer static prefix** (the text before the first `{`). `/api/{version}/list` beats `/{tenant}/users/list`.
6. **Registration order** breaks any remaining tie.

A trailing slash is ignored (`/shows/live/` matches `/shows/live`). `marko route:list` prints routes in this effective order.

### Named Routes and URL Generation

Give a route a `name` so links and redirects don't hard-code its path:

```php title="ShowController.php"
#[Get('/shows/{id:\d+}', name: 'shows.show')]
public function show(int $id): Response { /* ... */ }
```

Inject `RedirectorInterface` to redirect to a named route:

```php title="app/web/src/Controller/ShowController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;

class ShowController
{
    public function __construct(
        private RedirectorInterface $redirector,
    ) {}

    #[Post('/shows')]
    public function store(): Response
    {
        $show = $this->showService->create(/* ... */);

        return $this->redirector->toRoute('shows.show', ['id' => $show->id]);
    }
}
```

`toRoute()` answers with `303 See Other`, so the browser loads the next page with a `GET` after a form post. Pass `status: 302` for another redirect status. `Response::redirect($url)` is for a URL you already have, and defaults to `302`.

To flash a message with the redirect, or answer the same message as JSON to an API client, use the [message response](/docs/packages/session/#answering-with-a-message) from `marko/session`.

To build the URL itself, use `route()` in a [Latte](/docs/packages/view-latte/) or [Twig](/docs/packages/view-twig/) template. In PHP, inject `UrlGeneratorInterface`:

```php
$urlGenerator->route('shows.show', ['id' => 42]);                  // /shows/42
$urlGenerator->route('shows.show', ['id' => 42, 'tab' => 'cast']); // /shows/42?tab=cast
$urlGenerator->route('docs', ['path' => 'guides/routing']);        // /docs/guides/routing
$urlGenerator->route('shows.show', ['id' => 42], absolute: true);  // https://example.com/shows/42
```

- Values are URL-encoded with `rawurlencode()`. In a catch-all, each segment is encoded and the slashes are kept.
- Parameters the path doesn't use are appended as a query string.
- `absolute: true` prefixes the [configured](#configuration) base URL.

Each of these throws a `UrlGenerationException`:

- an unknown route name (the message suggests close matches)
- a missing or empty parameter
- a non-scalar parameter value
- a value that fails the parameter's constraint
- a value the router would not match back (see [Parameter Values and Filesystem Paths](#parameter-values-and-filesystem-paths)): a `/`, `.`, `..` or NUL byte in a normal parameter, or a `.`/`..` segment or NUL byte in a catch-all
- an absolute URL when no base URL is configured, or when the [configured](#configuration) one is malformed (`InvalidBaseUrlException`, a subclass)
- a route whose static path holds a character a browser rewrites (a space, a non-ASCII character, `"`, `<`, `>`, `^`, a backtick, `\` or `#`), or that starts with `//`. Start the path with a single slash and write those characters percent-encoded in the route attribute, for example `/caf%C3%A9` instead of `/café`.


Route names must be unique across the application. A duplicate name throws `RouteConflictException` at boot, naming both `Controller::action()` locations.

### Signed URLs

A signed URL can't be tampered with, and can expire. Use one for links that leave the app: email verification, one-click unsubscribe or approve links, time-limited share links. Inject `UrlSignerInterface`:

```php title="app/newsletter/src/Service/NewsletterMailer.php"
<?php

declare(strict_types=1);

namespace App\Newsletter\Service;

use DateTimeImmutable;
use Marko\Routing\Signing\UrlSignerInterface;

class NewsletterMailer
{
    public function __construct(
        private UrlSignerInterface $urlSigner,
    ) {}

    public function unsubscribeLink(int $subscriberId): string
    {
        return $this->urlSigner->signedRoute('newsletter.unsubscribe', ['id' => $subscriberId]);
        // https://example.com/newsletter/7/unsubscribe?signature=3f1c...
    }

    public function shareLink(string $token): string
    {
        return $this->urlSigner->signedRoute(
            'share.show',
            ['token' => $token],
            new DateTimeImmutable('+24 hours'),
        );
        // https://example.com/share/abc?expires=1793534400&signature=9a2e...
    }
}
```

Protect the route with `ValidSignatureMiddleware`:

```php title="NewsletterController.php"
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\ValidSignatureMiddleware;

#[Get('/newsletter/{id:\d+}/unsubscribe', name: 'newsletter.unsubscribe')]
#[Middleware(ValidSignatureMiddleware::class)]
public function unsubscribe(int $id): Response { /* ... */ }
```

A missing, tampered or expired signature throws `InvalidSignatureException`, an `HttpException` that renders as 403 with the message `This link is invalid.` or `This link has expired.`. To check a signature yourself, call `$urlSigner->hasValidSignature($request)` (returns a `bool`) or `$urlSigner->assertValidSignature($request)` (throws).

- `signedRoute()` builds an absolute URL by default. With `absolute: false` it returns a path, signed for the host of `APP_URL`, so it only validates there.
- `sign($url, $expiresAt)` signs a URL you built yourself, e.g. on a tenant's own host: `$urlSigner->sign('https://acme.example.com/share/abc')`. The URL must not already carry `signature` or `expires`, or a `#fragment`. `sign()` also refuses a broken or non-ASCII host, a control character, and a URL with a scheme but no host (such as `mailto:`).
- The HMAC-SHA256 signature covers the scheme, host, path, query string and expiry. A link signed for one host doesn't validate on another. Query parameters are sorted first, so reordering them doesn't break a link; adding, removing or changing one does. Signatures are compared with `hash_equals()`.
- Query parameters listed in `signing.ignored_parameters` are left out of the signature, so a link still validates when an email client or tracker appends them (`['utm_source', 'utm_medium', 'fbclid']`). `#[Middleware]` takes class names only, so this list is global.
- A request with a valid signature is still rejected with the same `This link is invalid.` 403 when its body (JSON or form) contains a key that is also a signed query parameter, including a dotted JSON key such as `user.id` against a signed `user[id]`. Otherwise `input()` and `#[FromInput]`, which prefer the body, would let the holder of the link substitute a signed value. Parameters in `signing.ignored_parameters` don't count.
- Expiry is checked against `Psr\Clock\ClockInterface` from [marko/clock](/docs/packages/clock/), so tests can freeze time with `FakeClock`.
- The request's scheme is `Request::scheme()` and its host is `Request::host()`. Without a trusted proxy they come from the server's `HTTPS` / `REQUEST_SCHEME` variables and the `Host` header; forwarded headers are ignored. Behind a proxy that terminates TLS, list the proxy in `routing.trusted_proxies` (see [Behind a Proxy](#behind-a-proxy)), or have the web server set `HTTPS=on` (e.g. `fastcgi_param HTTPS on;`). Otherwise `https://` links fail to validate.

> **Upgrading:** a form that repeats a signed query parameter in its body now gets a 403. Remove the field from the form, or leave the parameter out of the signed URL.

Templates get `signedRoute()` in [Latte](/docs/packages/view-latte/) and [Twig](/docs/packages/view-twig/), with the same arguments.

#### The signing key

`signing.key` (`URL_SIGNING_KEY`) is the secret that signs these URLs. Marko creates the signature with it and checks the signature with it, so anyone who knows the key can make a link your app accepts.

You need it only if the app uses signed URLs:

- [email verification](/docs/packages/authentication/#email-verification) links
- links you sign yourself, and routes with `ValidSignatureMiddleware`
- [temporary URLs and direct uploads on a local disk](/docs/packages/filesystem-local/#signed-urls-and-direct-uploads). An S3 disk signs its URLs with its own credentials

Otherwise leave it empty: the app boots and runs without it. The key is checked when a URL is signed or validated. An empty key, or one shorter than 32 bytes, throws `UrlSigningException` there; the signer never falls back to another key.

Keep the key private, use a different one in each environment, and don't reuse `ENCRYPTION_KEY`: one key, one purpose. Generate one with `routing:signing-key`:

```bash
marko routing:signing-key          # print a new key
marko routing:signing-key --write  # set it as URL_SIGNING_KEY in .env
```

`--write` refuses when `URL_SIGNING_KEY` already has a value. To rotate the key without breaking links already sent, add `--force`:

```bash
marko routing:signing-key --write --force
```

This sets a new `URL_SIGNING_KEY` and puts the old one first in `URL_SIGNING_PREVIOUS_KEYS` (comma-separated). New links are always signed with the current key. Links signed with a previous key keep validating until you remove it. Where the keys are set in the server's environment instead of `.env`, print a new key and make the same two changes there:

```bash title=".env"
URL_SIGNING_KEY=new-key...
URL_SIGNING_PREVIOUS_KEYS=old-key...
```

After a change, restart running workers, and run `marko discovery:cache` again if the server uses the discovery cache. See [Writing a secret to .env](/docs/packages/config/#writing-a-secret-to-env) for when the command refuses.

### Behind a Proxy

Behind a reverse proxy or load balancer, the web server sees the proxy as the visitor. Tell Marko which proxies to believe, and `Request::ip()`, `scheme()`, `isSecure()` and `host()` give what the visitor used. Every package that needs the visitor's address, scheme or host asks the request: rate limiting, signed URLs, HSTS, the page cache, forms and the debugbar.

```bash title=".env"
ROUTING_TRUSTED_PROXIES=10.0.0.1,172.16.0.0/12,fd00::/8
```

- `routing.trusted_proxies` (`ROUTING_TRUSTED_PROXIES`, comma-separated) lists addresses and ranges, IPv4 or IPv6. It is empty by default: the request is then exactly what the web server saw, and forwarded headers are ignored. A range with a prefix length of `0` (`0.0.0.0/0`, `::/0`) throws, use `*` instead.
- `routing.trusted_proxy_headers` (`ROUTING_TRUSTED_PROXY_HEADERS`) picks the header family: `x-forwarded` (the default) reads `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Host`; `forwarded` reads the standard `Forwarded` header. One family counts at a time, the other is ignored.
- Headers are read only when the address that connected (`REMOTE_ADDR`) is a listed proxy. From any other address they are ignored.

```php
use Marko\Routing\Http\Request;

$request->ip();                   // 203.0.113.9, the visitor
$request->server('REMOTE_ADDR');  // 10.0.0.1, the proxy that connected
$request->scheme();               // 'https'
$request->isSecure();             // true
$request->host();                 // 'example.com'
```

`server()`, `header()` and `headers()` always return the raw request. `server('REMOTE_ADDR')` is the proxy that connected.

#### How the values are read

- **Address:** the chain in `X-Forwarded-For` is read from the right. Listed proxies are skipped, and the first other address is the visitor's. A visitor can put anything at the start of the chain, so the left-most address is never used. The walk stops at an entry that is not an address.
- **Scheme and host:** when `X-Forwarded-Proto` or `X-Forwarded-Host` holds a list, the last value counts, the one your proxy wrote. Only `http` and `https` are accepted as a scheme. A host is a name, an IPv4 address or a bracketed IPv6 address, with an optional port.
- **`Forwarded`:** the elements are read from the right. The first element that is not a listed proxy gives the address, scheme and host together.
- **Unusable values** are ignored, never an error. The request falls back to the raw value, so a visitor cannot make a request throw with a header.
- **The port** comes from the host. `X-Forwarded-Port` is not read.

#### nginx

The proxy must set or clear every header of the chosen family. A header it passes through unchanged comes from the visitor, and the app cannot tell the difference. This example sets all three `X-Forwarded-*` headers:

```nginx title="nginx.conf"
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host $http_host;
}
```

`$proxy_add_x_forwarded_for` appends the connecting address to what the visitor sent. That is fine, because only the right-most address counts.

For the standard `Forwarded` header, set `ROUTING_TRUSTED_PROXY_HEADERS=forwarded` and have the proxy write the header itself. An IPv6 address must be in brackets and quotes, so use a `map`:

```nginx title="nginx.conf"
map $remote_addr $forwarded_for {
    ~:      "\"[$remote_addr]\"";
    default $remote_addr;
}

server {
    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $http_host;
        proxy_set_header Forwarded "for=$forwarded_for;proto=$scheme";
    }
}
```

Leave `host` out of `Forwarded` and let the proxy pass the visitor's `Host` header as usual, as above. A `host` parameter is safe only with a proxy that quotes the value and escapes quotes inside it. Anything else lets a visitor close the quote and write into the proxy's element.

#### Rules for your setup

- **More than one proxy:** the scheme and host are the last values, so the proxy next to the app must pass on the values of the first one and not append its own.
- **Underscores in header names:** the web server must drop header names with an underscore, as nginx does by default. Otherwise a visitor's `X_Forwarded_For` replaces the proxy's header.
- **`*`:** trusts whoever connects directly, and the visitor is then the right-most forwarded address. Use it only when the app cannot be reached except through the proxy. Entries listed next to `*` are the proxies to skip in the chain. `*` never skips a hop.
- **`real_ip`:** if nginx `real_ip` or a RoadRunner plugin already puts the visitor's address in `REMOTE_ADDR`, the proxy is not seen any more. Leave `routing.trusted_proxies` empty and have the web server set `HTTPS=on` there.
- **A wrong entry** in `routing.trusted_proxies`, or a value other than `x-forwarded` or `forwarded` in `routing.trusted_proxy_headers`, throws `TrustedProxyException` on the first request that carries a forwarded header. The setting is not read at boot, so an app without proxies never builds it. With the debugbar installed, the entry is checked at boot.

[Rate limiting](/docs/packages/ratelimiter/), the [debugbar](/docs/packages/debugbar/), [HSTS](/docs/packages/security/) and the [page cache](/docs/packages/page-cache/) all use this one setting. [marko/broadcasting-amphp](/docs/packages/broadcasting-amphp/) keeps its own.

### Route Prefixes

`#[RoutePrefix]` on a controller prefixes every route the class declares. The optional `namePrefix` is prepended to each route name:

```php title="app/api/src/Controller/ShowController.php"
<?php

declare(strict_types=1);

namespace App\Api\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

#[RoutePrefix('/api/v1', namePrefix: 'api.v1.')]
class ShowController
{
    #[Get('/shows', name: 'shows.index')]       // GET /api/v1/shows, name api.v1.shows.index
    public function index(): Response { /* ... */ }

    #[Get('/shows/{id:\d+}', name: 'shows.show')] // GET /api/v1/shows/{id:\d+}, name api.v1.shows.show
    public function show(int $id): Response { /* ... */ }
}
```

Slashes are normalised when joining, so `#[RoutePrefix('/api/')]` with `#[Get('shows')]` gives `/api/shows`, and `#[Get('/')]` gives `/api`. A prefix must start with `/`; anything else throws at boot. Unnamed routes stay unnamed.

The prefix belongs to the class that declares the method. A [`#[Preference]`](#overriding-vendor-routes) subclass without its own `#[RoutePrefix]` keeps the parent's prefix, including on methods it overrides. If the subclass declares its own prefix, that prefix applies only to the methods the subclass declares. Inherited routes keep the parent's prefix.

#### Prefix From Config

Pass `config:` to read the prefix from a config key, so the app decides where the routes live:

```php title="app/admin/src/Controller/DashboardController.php"
<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

#[RoutePrefix(config: 'admin.route_prefix')]
class DashboardController
{
    #[Get('/dashboard')]                        // GET /backstage/dashboard
    public function index(): Response { /* ... */ }
}
```

```php title="config/admin.php"
<?php

declare(strict_types=1);

return [
    'route_prefix' => '/backstage',
];
```

With both a literal prefix and `config:`, the config value comes first: `#[RoutePrefix('/api/v1', config: 'admin.route_prefix')]` with `admin.route_prefix` set to `/admin` gives `/admin/api/v1`.

The config value is checked when routes are discovered. Each failure throws a `RouteException`, except a missing key:

- It must start with `/`.
- It must not contain `{` or `}`. A route parameter in a config value would not match any controller argument.
- It must not contain characters `route()` refuses: a space, non-ASCII characters, `?`, `#`, a leading `//` and so on. Percent-encode them, for example `/caf%C3%A9` instead of `/café`.
- `/` means no extra prefix.
- A trailing slash is trimmed.

A `#[RoutePrefix]` with neither a prefix nor a `config:` key throws. A key that does not exist throws `ConfigNotFoundException`.

A subclass of `#[RoutePrefix]` works too (see [Your Own Attributes](#your-own-attributes)). Two prefix attributes on one class throw, because prefixes cannot be merged.

The resolved prefix is stored in the discovery cache. A cached boot keeps the prefix from when `discovery:cache` ran, so run it again after any change to the value:

- Editing a root `config/*.php` file makes the cached boot throw until you do.
- Editing a module's own config file has no effect until you do.
- Changing an environment variable that the config reads makes the first config read throw, which is not necessarily the boot.

### Unmatched Requests: 404 and 405

When a request matches no route, the router responds with:

- **`405 Method Not Allowed`** when the path matches a route of another method. The `Allow` header lists the methods that would work, e.g. `Allow: GET, HEAD, OPTIONS`.
- **`404 Not Found`** otherwise.

Both are thrown as `HttpException` and rendered by `ExceptionRenderer` --- JSON when the client asks for it, a minimal HTML page otherwise (see [Errors and HTTP Exceptions](#errors-and-http-exceptions)).

#### Which middleware runs

Only global middleware marked `#[RunsOnUnmatched]` runs for unmatched requests (404, 405 and the automatic OPTIONS response). Route middleware (`#[Middleware]`) never runs, because there is no route. Every other global middleware is skipped. That means no session start, no CSRF check, no authentication and no authorization. A scanner hitting `/wp-login.php` creates no session, and a `POST` to a typo'd URL gets a 404, not a CSRF 419.

| Global middleware | Runs on unmatched requests |
|---|---|
| `CorsMiddleware` ([`marko/cors`](/docs/packages/cors/)) | Yes --- preflights and CORS headers on 404/405 |
| `SessionMiddleware` (`marko/session-file`, `marko/session-database`) | No |
| `SecurityHeadersMiddleware` ([`marko/security`](/docs/packages/security/)) | Yes --- security headers on 404/405 |
| `CsrfMiddleware` ([`marko/security`](/docs/packages/security/)) | No |
| Authentication and `AuthorizationMiddleware` | No |
| `TokenRequestMiddleware` ([`marko/authentication-token`](/docs/packages/authentication-token/)) | No --- a token guard still finds the token's user through [`ActiveRequest`](#activerequest) |
| `LayoutMiddleware`, `PageCacheMiddleware` | No (they only act on matched routes anyway) |
| Your own global middleware | No, unless it declares `#[RunsOnUnmatched]` |

Because no session and no authentication run, the 404 and 405 pages are rendered without a session or an authenticated user. A custom `ExceptionRenderer` or error template must not depend on them: calling `$guard->check()` or reading the session there throws, since nothing prepared the session. For the same reason `QueuedCookiesMiddleware` ([`marko/authentication`](/docs/packages/authentication/)) does not run either: only the session guard queues cookies, and it never runs on an unmatched request.

To run your own global middleware on 404/405 responses (request logging, security headers), opt in on the class:

```php title="app/web/src/Http/Middleware/SecurityHeadersMiddleware.php"
<?php

declare(strict_types=1);

namespace App\Web\Http\Middleware;

use Marko\Routing\Attributes\RunsOnUnmatched;
use Marko\Routing\Middleware\MiddlewareInterface;

#[RunsOnUnmatched]
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    // ...
}
```

The attribute is read from the class listed under `globalMiddleware`, not from a `#[Preference]` that replaces it. Opt in only for middleware that does not depend on a route or on session state. In middleware that opts in, `$request->controller()` and `$request->action()` are `null`.

Because session and auth middleware do not run, a custom error page (an `ExceptionRenderer` Preference) must not read the session, the logged-in user, flash messages or a CSRF token when rendering a 404 or 405. The session is not started there, so a read of session data throws `SessionNotStartedException` and the 404 becomes a 500. The session guard throws `AuthException` naming `SessionMiddleware`. A token guard works there, because it reads the request through [`ActiveRequest`](#activerequest).

### HEAD and OPTIONS

- **HEAD**: when no `#[Head]` route matches, the GET route for the same path handles the request. The response keeps its status, headers and cookies, but the router always removes the body of a response to a HEAD request (including 404/405 pages). `Response::withoutBody()` does this and preserves the concrete response class; `send()` then skips `sendBody()` on a [streamed response](#file-and-streamed-responses), so a file is never read and an SSE stream is never opened.
- **OPTIONS**: when no `#[Options]` route matches but the path matches other routes, the router answers `204 No Content` with an `Allow` header (always including `HEAD` when `GET` is allowed, and `OPTIONS`). This automatic response goes through the global middleware marked `#[RunsOnUnmatched]`, so [`marko/cors`](/docs/packages/cors/) turns a browser preflight into a full CORS response. An OPTIONS request to an unknown path gets a 404.

### Adding Middleware

```php title="app/admin/src/Controller/AdminController.php"
<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use App\Web\Http\Middleware\AuthMiddleware;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Response;

class AdminController
{
    #[Get('/admin/dashboard')]
    #[Middleware(AuthMiddleware::class)]
    public function dashboard(): Response
    {
        return new Response('Admin dashboard');
    }
}
```

Middleware classes implement `MiddlewareInterface`:

```php title="app/web/src/Http/Middleware/AuthMiddleware.php"
<?php

declare(strict_types=1);

namespace App\Web\Http\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

class AuthMiddleware implements MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        if (!$this->isAuthenticated($request)) {
            return new Response('Unauthorized', 401);
        }

        return $next($request);
    }
}
```

`#[Middleware]` on a class applies to every route in the class, and to the routes a subclass (such as a `#[Preference]`) inherits. Class-level middleware and exclusions are collected from the class and all its ancestors. A subclass that overrides a routed action keeps the middleware that action had in its ancestors (see [Overriding Vendor Routes](#overriding-vendor-routes)).

#### Your Own Attributes

To bundle middleware under one name, extend `#[Middleware]`:

```php title="app/web/src/Attributes/SignedIn.php"
<?php

declare(strict_types=1);

namespace App\Web\Attributes;

use App\Web\Http\Middleware\AuthMiddleware;
use Attribute;
use Marko\Authentication\Middleware\EnsureEmailVerifiedMiddleware;
use Marko\Routing\Attributes\Middleware;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
readonly class SignedIn extends Middleware
{
    public function __construct()
    {
        parent::__construct([AuthMiddleware::class, EnsureEmailVerifiedMiddleware::class]);
    }
}
```

```php title="app/web/src/Controller/AccountController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Web\Attributes\SignedIn;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;

#[SignedIn]
class AccountController
{
    #[Get('/account')]
    public function show(): Response { /* ... */ }
}
```

The router treats the subclass like `#[Middleware]` itself. The same works for `#[WithoutMiddleware]`, `#[RoutePrefix]`, `#[DisableRoute]` and `#[InheritRoute]`. Two rules for the subclass:

- It needs its own `#[Attribute(...)]` line, because PHP does not inherit it.
- It must be `readonly`, except a subclass of `#[InheritRoute]`, which must not be.

A subclass and a plain `#[Middleware]`, or several subclasses, on one class or method merge in declaration order, and a class that appears twice runs once. The same attribute class twice on one element is a PHP error, as before.

Every attribute on a controller, its parent classes, its actions and their parameters must exist. If the class of one cannot be found, usually because of a missing `use` line, a misspelled name or a package that is not installed, the boot fails with an exception that names it. For a Marko attribute that is the `ModuleException` described under [Missing attribute classes](/docs/packages/core/#missing-attribute-classes), for any other a `RouteException`. Fix the name, install the package, or remove the attribute.

The same goes for a class that an attribute argument needs: a constant, an enum case or `new`. If `#[Get('/reports', name: RouteNames::REPORTS)]` names a `RouteNames` that does not exist, boot and `discovery:cache` fail with a `RouteException` that names the controller, the action, the attribute and the missing class. Install the package that provides the class, or fix its name. This covers attributes on controllers and their parent classes, on methods and on the parameters of routed actions. `RouteNames::class` is only a string, so it is not checked here.

A method attribute is also checked on a class that has no other route. The boot fails with a `RouteException` when its name is in a PSR-4 namespace of one of the app's modules and the class cannot be found. Without a `use` line, it fails when one of the app's own route attributes has that short name, and the error gives the line to add. An attribute from elsewhere, such as one for an IDE or PHPStan, is still ignored on classes that are no controllers.

### Skipping Middleware

Modules register **global** middleware that runs on every route. `marko/session-file` and `marko/session-database` register the session middleware, for example. `#[WithoutMiddleware]` removes middleware from one route, or from every route in a class. It accepts a class name or an array, and it works on global and route middleware alike:

```php title="app/api/src/Controller/WebhookController.php"
<?php

declare(strict_types=1);

namespace App\Api\Controller;

use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Marko\Session\Middleware\SessionMiddleware;

#[WithoutMiddleware(SessionMiddleware::class)]
class WebhookController
{
    #[Post('/webhooks/stripe')]
    public function stripe(): Response { /* ... */ }
}
```

With [`marko/security`](/docs/packages/security/) installed, `CsrfMiddleware` is global as well, and a webhook receiver like this one excludes it alongside the session: `#[WithoutMiddleware([SessionMiddleware::class, CsrfMiddleware::class])]`. A subclass of `#[WithoutMiddleware]` works too.

The route's stack is global middleware, then route middleware, then the global middleware marked `#[RunsInnermost]` (see [Innermost global middleware](#innermost-global-middleware)), minus the excluded classes. Unmatched requests (404/405) have no route to exclude anything; they run only the global middleware marked `#[RunsOnUnmatched]` (see [Which middleware runs](#which-middleware-runs)).

If a route excludes middleware that is neither global nor on the route, boot fails with a `RouteException`. That catches a typo in the class name, and it catches a driver package that isn't installed. A silent no-op would leave the middleware running. The [stateless API recipe](/docs/packages/session/#stateless-routes) shows the session case in full.

### Innermost Global Middleware

Global middleware normally wraps every route middleware. A global middleware that turns the controller's result into the final response (layout rendering in [`marko/layout`](/docs/packages/layout/), for example) needs the opposite: it should run directly around the controller, so route middleware sees, and can decorate, the final response. The same holds for a check that should only reach requests the route's own middleware let through, such as `CsrfMiddleware` in [`marko/security`](/docs/packages/security/). Mark it `#[RunsInnermost]`:

```php title="app/web/src/Http/Middleware/WrapInFrameMiddleware.php"
<?php

declare(strict_types=1);

namespace App\Web\Http\Middleware;

use Marko\Routing\Attributes\RunsInnermost;
use Marko\Routing\Middleware\MiddlewareInterface;

#[RunsInnermost]
class WrapInFrameMiddleware implements MiddlewareInterface
{
    // ...
}
```

For a matched route the stack becomes: global middleware, route middleware, then the `#[RunsInnermost]` global middleware in their declaration order, then the controller. A route middleware that denies the request (an auth redirect, a 403) answers before the innermost middleware runs, and headers or cookies a route middleware adds to the response returned by `$next()` are kept. `#[WithoutMiddleware]` excludes innermost middleware like any other. As with `#[RunsOnUnmatched]`, the attribute is read from the class listed under `globalMiddleware`, not from a `#[Preference]` that replaces it.

### Decorating Responses

Middleware that adds headers, cookies, or changes the status code should decorate the response returned by `$next()` rather than construct a new one:

```php title="app/web/src/Http/Middleware/SecurityHeadersMiddleware.php"
<?php

declare(strict_types=1);

namespace App\Web\Http\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $response = $next($request);

        return $response->withHeader('X-Frame-Options', 'DENY');
    }
}
```

`withHeader()`, `withHeaders()`, `withStatus()`, and `withCookie()` each return a clone of the response, preserving its concrete class. Rebuilding a response instead, e.g. `new Response($response->body(), $response->statusCode(), $headers)`, silently discards subclass identity --- a `StreamingResponse` returned by an SSE endpoint would be downgraded to a plain `Response` and its stream would never send. Always decorate, never rebuild.

### Setting Cookies

Attach a cookie to a response with `withCookie()`:

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Cookie;
use Marko\Routing\Http\Response;

#[Get('/login')]
public function login(): Response
{
    return Response::json(['ok' => true])
        ->withCookie(new Cookie(
            name: 'session',
            value: $sessionId,
            expires: time() + 3600,
            path: '/',
            secure: true,
            httpOnly: true,
            sameSite: 'Lax',
        ));
}
```

`expires: null` or `expires: 0` omits the `Expires` attribute entirely, producing a browser-session cookie instead of a persistent one. Cookie values are `rawurlencode()`d automatically, so a value containing `;` cannot inject a second attribute. An invalid cookie name throws `CookieException`, as does `sameSite: 'None'` without `secure: true` --- browsers silently drop such cookies, so Marko fails loudly instead.

To give a cookie a lifetime instead of a timestamp, pass `maxAge` as a PHP 8.6 `Time\Duration`. Browsers count it from when they receive the cookie, so it is unaffected by clock skew between server and client, and it wins over `Expires` when both are sent:

```php
use Marko\Routing\Http\Cookie;
use Time\Duration;

// Remember the user for 30 days
$response = $response->withCookie(new Cookie(
    'remember',
    $token,
    path: '/',
    secure: true,
    httpOnly: true,
    sameSite: 'Lax',
    maxAge: Duration::fromHours(24 * 30),
));

// Delete the cookie: Max-Age=0 expires it immediately
$response = $response->withCookie(new Cookie('remember', path: '/', maxAge: Duration::fromSeconds(0)));
```

`maxAge` emits only `Max-Age=`, in whole seconds rounded up; no `Expires` is derived from it. Pass `expires` as well if you need to support clients that predate `Max-Age`. A zero or negative `maxAge` is sent as `Max-Age=0`, which deletes the cookie. `expires` is still a Unix timestamp.

Coming from 0.16? See [Time Values Are Durations](/docs/guides/upgrading/0-17/#time-values-are-durations) in the upgrade guide.

Read cookies sent by the client with `Request::cookie()`, which mirrors `query()` and `post()`:

```php
$sessionId = $request->cookie('session');
```

### Dates in JSON

`Response::json()` writes every `DateTimeInterface` as an RFC 3339 string with its offset, at any depth. This includes the date properties of an entity:

```php
return Response::json([
    'title' => $post->title,
    'published_at' => $post->publishedAt, // DateTimeImmutable, or null
]);
```

```json
{"title": "Hello World", "published_at": "2026-12-18T09:30:00-05:00"}
```

The date keeps its own timezone. Dates read from the database are in [`database.timezone`](/docs/packages/database/#datetimes-and-timezones), UTC by default, so they end in `+00:00`. Fractions of a second are left out.

A client can send the string back as it is. The [`date`](/docs/packages/validation/) rule accepts it, and `new DateTimeImmutable($value)` gives the same instant, to the second. In a query string the client must encode it (`encodeURIComponent()` in JavaScript), because a plain `+` there means a space.

For another format, format the date yourself. A string is never changed:

```php
return Response::json([
    'published_on' => $post->publishedAt?->format('Y-m-d'),
    'synced_at' => $syncedAt->format(DateTimeInterface::RFC3339_EXTENDED), // with milliseconds
]);
```

An object that implements `JsonSerializable` is written as its `jsonSerialize()` result, which `#[Hidden]` does not filter. That includes date classes that do, such as Carbon. A plain date inside the array that `jsonSerialize()` returns is written like any other date.

An [`EntityCollection`](/docs/packages/database/#collections-in-json) becomes a list of its entities, and a [paginator](/docs/packages/pagination/#api-response-serialization) its `items`, `meta` and `links`, so both can go into `Response::json()` as they are. A `Uri\Rfc3986\Uri` or `Uri\WhatWg\Url` becomes its string. Any other object becomes its public properties, without those marked [`#[Hidden]`](/docs/packages/core/#hidden-properties).

Inertia props, server-sent events, broadcasts, webhook deliveries and the HTTP client's `json` option write dates the same way. To get the same JSON in your own code, use [`JsonEncoder`](/docs/packages/core/#encoding-json-for-clients).

### Values That Cannot Be Written as JSON

`Response::json()` throws `Marko\Core\Exceptions\UnencodableValueException` for an object that JSON would write as `{}` although it can hold data, at any depth. Examples are a closure, a generator, an exception, and a class whose properties are all private. The message names the class and the path, such as `Closure cannot be written as JSON, at account.tags[2].link`. The exception extends `JsonException`.

Call the closure and pass its result, use `iterator_to_array()` for an iterator, or make your own class implement `JsonSerializable`. `stdClass`, an empty `ArrayObject` and a class without properties still become `{}`. See [Objects That Cannot Be Written](/docs/packages/core/#objects-that-cannot-be-written) for the full rule.

### Reading JSON Bodies

A request whose `Content-Type` is `application/json` (or any `+json` type, such as `application/vnd.api+json`) has its body decoded once, the first time it is read. Read it with `json()`, using dot-notation for nested keys:

```php
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

#[Post('/api/users')]
public function store(Request $request): Response
{
    $email = $request->json('user.email');
    $roles = $request->json('user.roles', []);

    return Response::json(['email' => $email], 201);
}
```

JSON fields bind to controller parameters marked `#[FromBody]` (or `#[FromInput]`), the same way form fields do:

```php
#[Post('/api/shows')]
public function create(
    #[FromBody] string $title,
    #[FromBody] int $count,
): Response
{
    // POST {"title": "Live at Five", "count": 7}
    return Response::json(['title' => $title, 'count' => $count], 201);
}
```

`input()` reads from whichever body the request carries (the JSON body for JSON requests, form data otherwise) and falls back to the query string, so one controller can serve both kinds of client:

```php
$title = $request->input('title', 'Untitled');
```

A malformed JSON body throws `MalformedJsonException` when it is read, never silently returning an empty payload. It implements `HttpExceptionInterface`, so the pipeline renders it as a `400` wherever it is thrown --- while binding controller parameters or inside your controller. `wantsJson()` follows the [JSON or HTML](#json-or-html) rule, so you can pick a response format for the client:

```php
if ($request->wantsJson()) {
    return Response::json(['ok' => true]);
}
```

### Handling File Uploads

Uploaded files arrive as `Marko\Routing\Http\UploadedFile` objects, keyed like the form fields that sent them. `file()` returns one file, `files()` returns a list for multi-file inputs (`name="photos[]"`), and nested fields use dot-notation (`user.avatar`):

```php
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

#[Post('/profile/avatar')]
public function upload(Request $request): Response
{
    $avatar = $request->file('avatar');

    if (
        $avatar === null
        || !$avatar->isValid()
    ) {
        return new Response('Upload an image', 422);
    }

    $extension = $avatar->guessExtension() ?? 'bin';
    $avatar->moveTo("/var/app/storage/avatars/" . bin2hex(random_bytes(16)) . ".$extension");

    return new Response('Saved', 201);
}
```

The client filename and media type are untrusted: `mimeType()` and `guessExtension()` inspect the file contents with `finfo` instead. Inputs submitted without a file are left out, so `hasFile()` is `false` for them. An upload that failed (for example, larger than `upload_max_filesize`) is still present but not valid; moving it, or moving any file twice, throws `UploadedFileException` naming the reason. A move or read that the operating system refuses throws the same exception with that reason in its context. Calling `file()` on a multi-file input also throws --- use `files()` there. When the request's `Content-Length` is over `post_max_size`, `file()`, `files()` and `hasFile()` throw `RequestBodyTooLargeException`, rendered as a `413` (see [Request](#request)).

To check type and size with 422 errors in the same shape as the rest of the form, use the file rules in [`marko/validation`](/docs/packages/validation/#validating-file-uploads) (`file`, `image`, `mimes`, `mimetypes`, `max_size`, `min_size`) instead of hand-written checks. `UploadedFile` implements `Marko\Core\Contracts\UploadedFileInterface`, the contract those rules depend on.

To store an upload through [`marko/media`](/docs/packages/media/), build a `Marko\Media\Value\UploadedFile` from it:

```php
use Marko\Media\Value\UploadedFile as MediaUpload;

$media = $mediaManager->upload(new MediaUpload(
    $avatar->clientFilename(),
    $avatar->tempPath(),
    $avatar->mimeType(),
    $avatar->size(),
    $avatar->guessExtension() ?? 'bin',
));
```

### Streaming a Raw Body

`body()` returns the whole raw body as a string. For a large raw upload, such as a video or one part of a resumable upload sent as `application/octet-stream`, copy it to a file instead, so it never has to fit in `memory_limit`:

```php
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

public function upload(
    Request $request,
): Response {
    $path = tempnam(sys_get_temp_dir(), 'upload-');
    $target = fopen($path, 'wb');

    try {
        $copied = $request->copyBodyTo($target);
    } catch (RequestBodyTooLargeException|RequestBodyStreamException $e) {
        fclose($target);
        unlink($path);

        throw $e;
    }

    fclose($target);

    return new Response("Saved $copied bytes", 201);
}
```

`copyBodyTo()` reads the body in chunks of 64 KB and returns the number of bytes written. It does not close the target. The `post_max_size` limit holds while it copies, also when the request has no `Content-Length`: the target never gets more bytes than the limit. When the limit is passed, `RequestBodyTooLargeException` (`413`) is thrown and the target holds an incomplete copy, so delete it. Any other failure (a target that is not a writable stream, a write that cannot be finished, a source that was closed or stops early) throws `RequestBodyStreamException`, and the target may hold an incomplete copy then too. The example deletes it in both cases.

Under RoadRunner `post_max_size` does not apply. Its own [`max_request_size`](/docs/packages/roadrunner/#request-size-limit) bounds the body before it reaches PHP.

A client can send fewer bytes than its `Content-Length`. Compare the returned count with the `Content-Length` header to detect an upload that was cut off.

`bodyStream()` returns the body as a readable stream. Only the declared `Content-Length` is checked on this path. A body without one is bounded by the server's own limits only. Under RoadRunner the body is built on one stream, so every call returns the same handle: a later `bodyStream()`, `copyBodyTo()` or `body()` rewinds it, and closing it makes those throw.

These methods are for raw bodies only. PHP parses a `multipart/form-data` post itself and leaves its raw body empty, so read those uploads with `file()`.

### File and Streamed Responses

`Response` holds its body as a string. For a large file or a body generated on the fly, return a response that implements `Marko\Routing\Http\StreamedResponseInterface` instead: its `body()` is `''`, and `Response::send()` emits the headers and then calls `sendBody()`, which writes the body in chunks. Runtimes and middleware check for the interface, so [`marko/page-cache`](/docs/packages/page-cache/) never caches one and [`marko/roadrunner`](/docs/packages/roadrunner/#file-downloads-and-streamed-responses) collects its body into a PSR-7 stream instead of reading the empty `body()`.

#### Serving a file

`FileResponse::fromSource()` takes the request and a `FileSourceInterface`. It streams the file in 64 KB chunks without loading it into memory, and answers the request's `Range` and validator headers:

```php title="VideoController.php"
use Marko\Routing\Attributes\Get;
use Marko\Routing\File\LocalFileSource;
use Marko\Routing\Http\ContentDisposition;
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\Request;
use Marko\Routing\SafePath;

#[Get('/videos/{name}')]
public function show(
    Request $request,
    string $name,
): FileResponse
{
    $source = new LocalFileSource(SafePath::join('/var/app/storage/videos', $name));

    return FileResponse::fromSource($request, $source);
}

#[Get('/videos/{name}/download')]
public function download(
    Request $request,
    string $name,
): FileResponse
{
    $source = new LocalFileSource(SafePath::join('/var/app/storage/videos', $name));

    return FileResponse::fromSource($request, $source)
        ->withDisposition(ContentDisposition::attachment($source->filename()));
}
```

Files whose detected type is active content (`text/html`, `application/xhtml+xml`, `image/svg+xml`, any XML type including `+xml`, and JavaScript) are sent with `Content-Disposition: attachment` by default, so an uploaded HTML or SVG file can't render in your app's origin. To render one inline on purpose, call `->withDisposition(ContentDisposition::inline())`. Every file response except a `304` carries `X-Content-Type-Options: nosniff`.

> **Upgrading:** HTML, SVG, XML and JavaScript files served through `FileResponse` now download instead of rendering. Opt in to inline display with `withDisposition(ContentDisposition::inline())`.

Always build a request-derived path with [`SafePath::join()`](#parameter-values-and-filesystem-paths). `LocalFileSource` throws `FileResponseException` when the file is missing, is a directory or is unreadable, or when the operating system refuses to open it (the reason is in the context); check `is_file()` first and throw `HttpException::notFound()` when a missing file is the client's problem.

| Request | Response |
| --- | --- |
| Plain `GET` | `200` with the whole file, `Content-Length`, `Content-Type` (detected with `finfo`), `Last-Modified`, a weak `ETag` (size and mtime) and `Accept-Ranges: bytes` |
| `Range: bytes=0-99`, `bytes=500-` or `bytes=-500` (suffix) | `206 Partial Content` with `Content-Range: bytes 0-99/1234` and that slice. Browsers need this to seek in a `<video>`, and Safari won't play video without it |
| A range past the end of the file, or a malformed one | `416 Range Not Satisfiable` with `Content-Range: bytes */1234` (`RangeNotSatisfiableException`) |
| Several ranges (`bytes=0-99,200-299`) | `200` with the whole file. `multipart/byteranges` is not supported |
| `If-None-Match` with the current ETag, or `If-Modified-Since` not older than the file | `304 Not Modified`, no body |
| `Range` with an `If-Range` that no longer matches | `200` with the whole file |

`If-None-Match` wins over `If-Modified-Since`. `If-Range` needs a strong match, so an `If-Range` ETag never matches the weak ETag and the client gets the whole file; an `If-Range` date equal to `Last-Modified` allows the range. `Range` is only honoured on `GET`. Override the detected type with `->withHeader('Content-Type', 'video/mp4')`.

#### Files on a filesystem disk

`FilesystemFileSource` serves a file from any [`marko/filesystem`](/docs/packages/filesystem/) disk (local, S3). A whole file streams through `readStream()`. marko/routing only suggests marko/filesystem, so install it and a driver first:

```bash
composer require marko/filesystem marko/filesystem-local
```

```php
use Marko\Routing\File\FilesystemFileSource;

$source = new FilesystemFileSource($this->filesystemManager->disk('videos'), $path);

return FileResponse::fromSource($request, $source);
```

A request for a range is answered with `readRange()` when the disk has [ranged reads](/docs/packages/filesystem/#reading-a-byte-range). On S3 that is an HTTP `Range` request, so only the range is fetched. On S3, a plugin or Preference that changes what `readStream()` returns does not see these requests: [cover `readRange()` too](/docs/packages/filesystem-s3/#customization). On a local disk it does, because `readRange()` [opens the file through `readStream()`](/docs/packages/filesystem-local/#customization). On a disk without ranged reads, the bytes before the range are skipped: by seeking, or on a stream that cannot seek by reading and discarding them. Implement `FileSourceInterface` yourself for any other storage.

#### Content-Disposition

`ContentDisposition` builds and parses the header. `ContentDisposition::inline($filename)` and `ContentDisposition::attachment($filename)` take an optional filename and throw `ContentDispositionException` for an empty name or one containing CR, LF, NUL, `/` or `\`. `toHeaderValue()` gives the RFC 6266 form: a non-ASCII name is sent as an ASCII fallback plus `filename*=UTF-8''...`:

```php
ContentDisposition::attachment('Résumé.pdf')->toHeaderValue();
// attachment; filename="R_sum_.pdf"; filename*=UTF-8''R%C3%A9sum%C3%A9.pdf
```

`ContentDisposition::fromHeader($value)` parses a header back (preferring `filename*`), and `type()` returns `DispositionType::Inline` or `DispositionType::Attachment`. On a plain `Response`, use `->withHeader('Content-Disposition', $disposition->toHeaderValue())`.

#### Offloading files to the web server

In production, let the web server send the bytes. Set `routing.file_offload` and build file responses with `FileResponseFactory`, which applies it:

```php title="config/routing.php"
'file_offload' => [
    'header' => 'X-Accel-Redirect',
    'prefix_map' => ['/var/app/storage/videos/' => '/protected-videos/'],
],
```

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\File\LocalFileSource;
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\FileResponseFactory;
use Marko\Routing\Http\Request;
use Marko\Routing\SafePath;

public function __construct(
    private FileResponseFactory $fileResponseFactory,
) {}

#[Get('/videos/{name}')]
public function show(
    Request $request,
    string $name,
): FileResponse
{
    $source = new LocalFileSource(SafePath::join('/var/app/storage/videos', $name));

    return $this->fileResponseFactory->fromSource($request, $source);
}
```

With offload on, a `LocalFileSource` response carries `Content-Type`, `Last-Modified` and the offload header with an empty body; the server handles `Range` and `Content-Length`. The prefix map replaces the longest matching local prefix (`/var/app/storage/videos/intro.mp4` becomes `/protected-videos/intro.mp4`, an nginx `internal` location). `X-Accel-Redirect` requires a prefix map; with `X-Sendfile` and an empty map the local path is sent as is. A file outside every mapped prefix throws `FileResponseException`, as does any other header name. Offload is never auto-detected, and other file sources (a remote disk has no local path) are always streamed by PHP. `FileResponse::fromSource()` called without a `FileOffload` never offloads.

#### Streaming generated content

`StreamedResponse` takes a callback that receives the `OutputStreamer` and writes chunks as it produces them:

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\OutputStreamer;
use Marko\Routing\Http\StreamedResponse;

#[Get('/reports/orders.csv')]
public function export(): StreamedResponse
{
    return new StreamedResponse(
        callback: function (OutputStreamer $outputStreamer): void {
            $outputStreamer->write("id,total\n");

            foreach ($this->orderRepository->cursor() as $order) {
                if (!$outputStreamer->write("$order->id,$order->total\n")) {
                    return; // the client disconnected
                }
            }
        },
        headers: ['Content-Type' => 'text/csv'],
    );
}
```

`OutputStreamer::prepare()` (called before the body) drains every output buffer, enables implicit flush and lifts the time limit; `write()` echoes and flushes one chunk and returns `false` once `connection_aborted()` reports the client gone. The callback is not called for HEAD requests. In tests, read the body with [`TestResponse::streamedContent()`](/docs/packages/testing/#streamed-and-file-responses).

#### Writing your own streamed response

Extend `AbstractStreamedResponse` and implement `sendBody()`, writing through `$this->outputStreamer()`. A class that implements `StreamedResponseInterface` directly also needs `withOutputStreamer()`, which tests use to swap in a streamer that leaves output buffers alone. Subclasses that still override `send()` keep working, but move the body into `sendBody()` so HEAD handling, page-cache and RoadRunner see the response as streamed.

### Overriding Vendor Routes

Use [Preferences](/docs/packages/core/) to replace a vendor's controller:

```php title="app/web/src/Controller/MyPostController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Http\Response;
use Vendor\Blog\PostController;

#[Preference(replaces: PostController::class)]
class MyPostController extends PostController
{
    #[Get('/blog')]  // Your route takes over
    public function index(): Response
    {
        return new Response('My custom blog');
    }
}
```

Inherited routes keep everything the parent declared: path, `#[RoutePrefix]`, name, class-level `#[Middleware]` and `#[WithoutMiddleware]`. They dispatch to your class.

An override must repeat the parameter attributes of the action it replaces, such as `#[CurrentUser]`. PHP does not inherit them, and route discovery throws when one is missing (see [Parameter Attributes](#parameter-attributes)).

An override that declares its own route attribute keeps the middleware the same action had in every ancestor class: `#[Middleware]`, the route attribute's `middleware:` argument and `#[WithoutMiddleware]` exclusions. Overriding an admin action does not drop its `AdminAuthMiddleware`, and overriding a login action does not drop its rate-limit or CSRF middleware. The stack is built in this order, with duplicates dropped (first occurrence wins):

1. Class-level middleware, from the whole hierarchy
2. Method-level middleware of the ancestors, root ancestor first
3. The override's own middleware

An `#[InheritRoute]` override keeps the parent's path and name, and also picks up the child's class-level `#[Middleware]` and `#[WithoutMiddleware]` and any `#[Middleware]` or `#[WithoutMiddleware]` on the override itself.

To drop inherited middleware on purpose, exclude it on the override:

```php title="app/web/src/Controller/MyAdminController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use App\Admin\Controller\AdminController;
use App\Admin\Middleware\LegacyAuditMiddleware;
use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;

#[Preference(replaces: AdminController::class)]
class MyAdminController extends AdminController
{
    #[Get('/admin/dashboard')]
    #[WithoutMiddleware(LegacyAuditMiddleware::class)]
    public function dashboard(): Response { /* ... */ }
}
```

An exclusion a parent action declared cannot be undone by a child. A subclass of `#[InheritRoute]` or `#[WithoutMiddleware]` counts like the attribute itself.

#### Upgrading

An override that relied on dropping the parent's method-level middleware by redeclaring the route must now say so with `#[WithoutMiddleware]`. Without it, the parent's middleware now runs on the override.

Route-guard attributes are inherited too. `#[Can]`, `#[RateLimit]`, `#[RequiresPermission]` and `#[WebhookEndpoint]` are resolved across the controller's class hierarchy, so an override or a child of an abstract base keeps the parent's protection. For an action, the method-level attribute from the nearest class (child first) that declares the action with the attribute wins. If none does, the class-level attribute from the nearest class carrying it applies. A method-level attribute always beats a class-level one, even a class-level one on the child.

To open an inherited route on purpose, re-declare the route in the subclass with `#[WithoutMiddleware(AuthorizationMiddleware::class)]`. An `#[InheritRoute]` override does the same by putting `#[WithoutMiddleware(AuthorizationMiddleware::class)]` on the override.

Upgrade note: a subclass that previously dropped a parent's `#[Can]`, `#[RateLimit]` or `#[RequiresPermission]` is now protected or throttled by it.

### Disabling Routes

Explicitly remove an inherited route:

```php title="app/web/src/Controller/MyPostController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Attributes\DisableRoute;
use Marko\Routing\Http\Response;
use Vendor\Blog\PostController;

#[Preference(replaces: PostController::class)]
class MyPostController extends PostController
{
    #[DisableRoute]  // Removes /blog/{slug} route
    public function show(
        string $slug,
    ): Response {
        // Method still exists but has no route
    }
}
```

A subclass of `#[DisableRoute]` works too.

### Route Conflicts

If two modules define the same route, Marko throws `RouteConflictException` at boot:

```
Duplicate route defined for GET /products
Existing: Vendor\Catalog\ProductController::index(), New: App\Store\ProductController::list()
Use #[Preference] to replace the existing controller, or change the route path to avoid conflicts.
```

Two routes with the same name fail the same way. The error lists both `Controller::action()` locations.

### Errors and HTTP Exceptions

Throw `HttpException` from a controller or middleware to respond with an error status. There is no global `abort()` helper --- throw the exception explicitly:

```php title="app/blog/src/Controller/ArticleController.php"
use App\Blog\Entity\Article;
use App\Blog\Repository\ArticleRepository;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Response;

#[Post('/articles/{article}/publish')]
public function publish(
    #[BindEntity(ArticleRepository::class)] Article $article,
): Response {
    if ($article->published) {
        throw HttpException::conflict('This article is already published.');
    }

    // ...
}
```

A record that does not exist needs no code of yours: [`#[BindEntity]`](/docs/packages/database/#entities-from-route-parameters) and `findOrFail()` from `marko/database` answer with a `404`.

Named constructors cover the common cases: `badRequest()`, `unauthorized()`, `forbidden()`, `notFound()`, `methodNotAllowed(['GET', 'HEAD'])` (sets `Allow`), `conflict()`, and `tooManyRequests(retryAfter: Duration::fromSeconds(60))` (sets `Retry-After` in whole seconds, rounded up; a negative `Duration` throws `Marko\Core\Exceptions\InvalidDurationException`). For anything else use the constructor, which accepts any `400`--`599` status plus headers and extra client-safe data:

```php
throw new HttpException(
    statusCode: 409,
    message: 'That slug is already taken.',
    data: ['field' => 'slug'],
);
```

The message is client-facing: it is sent as `message` in the response body. When omitted it defaults to the status reason phrase (`Not Found`, `Conflict`, ...).

#### Where errors are rendered

The middleware pipeline catches any exception implementing `Marko\Core\Exceptions\HttpExceptionInterface` **at the depth it was thrown** and turns it into a `Response`. Every middleware outside that point still runs, so CORS headers, security headers, session saving and similar decorations apply to error responses too. (A 404 or 405 from the router itself only passes through the global middleware marked `#[RunsOnUnmatched]`; see [Which middleware runs](#which-middleware-runs).) This works the same under PHP-FPM and [RoadRunner](/docs/packages/roadrunner/).

Any other throwable is an unexpected exception. The pipeline hands it once to the [unhandled exception handler](#reporting-and-rendering-unexpected-exceptions) to report. By default the handler renders nothing, so the exception still propagates out of `Router::handle()` to the installed error handler ([`marko/errors-simple`](/docs/packages/errors-simple/) or [`marko/errors-advanced`](/docs/packages/errors-advanced/)), which renders a `500`.

#### Framework exceptions

These framework exceptions implement `HttpExceptionInterface`, so they render without any glue code:

| Exception | Status | Body |
|---|---|---|
| `Marko\Routing\Exceptions\InvalidRouteParameterException` | `400` | `{"message": "Missing required parameter 'id' of type 'int'"}` |
| `Marko\Routing\Exceptions\UnsafePathException` | `404` | `{"message": "Not Found"}` (never the rejected path) |
| `Marko\Routing\Exceptions\RequestBodyTooLargeException` | `413` | `{"message": "The request body is too large."}` |
| `Marko\Security\Exceptions\CsrfTokenMismatchException` | `419` | `{"message": "CSRF token mismatch."}` |
| `Marko\Validation\Exceptions\ValidationException` | `422` | `{"message": "The given data was invalid.", "errors": {"email": ["..."]}}` |
| `Marko\Database\Exceptions\EntityNotFoundException` | `404` | `{"message": "Not found."}` (never the entity class or ID) |
| `Marko\Database\Exceptions\UniqueConstraintViolationException` | `409` | `{"message": "Conflict."}` (never the constraint, SQL or values) |
| `Marko\Database\Exceptions\ForeignKeyConstraintViolationException` | `409` | `{"message": "Conflict."}` (never the constraint, SQL or values) |
| `Marko\Authorization\Exceptions\AuthorizationException` | `403` | `{"message": "Forbidden."}` (never the ability or resource) |
| `Marko\Pagination\Exceptions\InvalidCursorException` | `400` | `{"message": "Invalid cursor."}` (never the received cursor) |

Your own exceptions can implement the interface too --- useful for domain exceptions in packages that should not depend on `marko/routing`:

```php title="app/billing/src/Exceptions/SubscriptionExpiredException.php"
<?php

declare(strict_types=1);

namespace App\Billing\Exceptions;

use Marko\Core\Exceptions\HttpExceptionInterface;
use RuntimeException;

class SubscriptionExpiredException extends RuntimeException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 402;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function getResponseData(): array
    {
        return ['message' => 'Your subscription has expired.'];
    }
}
```

Only `getResponseData()` reaches the client. The exception message, file, and trace are never rendered, in any environment.

When `getResponseData()` holds a value that cannot be [written as JSON](#values-that-cannot-be-written-as-json), the exception is still answered with its own status and headers, and the body holds only `message`. The reason goes to PHP's error log.

#### JSON or HTML

One rule decides whether a response is JSON. `Request::wantsJson()`, `ExceptionRenderer`, the middleware that answer `401`, `403` and `423` instead of redirecting, the [marko/errors-simple](/docs/packages/errors-simple/) and [marko/errors-advanced](/docs/packages/errors-advanced/) handlers, and the boot error page all use it:

- When `Accept` names HTML (`text/html`, `application/xhtml+xml`) or JSON (`application/json`, any `+json` type such as `application/problem+json`), the one with the higher `q` wins, and JSON wins a tie. `q=0` refuses a type.
- With no `Accept` header, an empty one, or only `*/*`, a JSON `Content-Type` means JSON.
- Anything else is not JSON. A wildcard next to a named type never beats it.
- Media types match whole and without regard to case, so `application/json-seq` is not JSON.

`ExceptionRenderer` renders JSON under this rule. The body is the response data with a `message` key guaranteed. Otherwise it renders a minimal HTML page showing the status and message. The exception's headers are added in both cases.

#### HTTP exception responders

A responder answers some HTTP exceptions with a response of its own instead of the error page --- for example [marko/forms](/docs/packages/forms/) redirects a failed HTML form back with its errors flashed, and, when you turn it on, a form posted with an expired CSRF token back with a message instead of the `419`. Implement `HttpExceptionResponderInterface` and mark the class with `#[HttpExceptionResponder]`; it is discovered in any module's `src/`. Return a `Response` to handle the exception, or `null` to pass:

```php title="app/billing/src/Http/SubscriptionExpiredResponder.php"
<?php

declare(strict_types=1);

namespace App\Billing\Http;

use App\Billing\Exceptions\SubscriptionExpiredException;
use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Attributes\HttpExceptionResponder;
use Marko\Routing\Http\HttpExceptionResponderInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

#[HttpExceptionResponder(
    priority: 10,
    exception: SubscriptionExpiredException::class,
)]
class SubscriptionExpiredResponder implements HttpExceptionResponderInterface
{
    public function respond(
        HttpExceptionInterface $exception,
        Request $request,
    ): ?Response {
        if ($request->wantsJson()) {
            return null;
        }

        return Response::redirect('/billing', 303);
    }
}
```

The optional `exception`, `method` and `path` filters decide which exceptions the responder is asked about. Each takes one value or a list:

```php
#[HttpExceptionResponder(
    exception: [SubscriptionExpiredException::class, PaymentFailedException::class],
    method: ['GET', 'POST'],
    path: 'billing/*',
)]
```

- Filters combine with AND, and the entries in one list combine with OR. The example above matches a subscription or payment exception on a `GET` or `POST` request under `/billing`.
- `exception` takes classes or interfaces. A parent class or interface also covers its subclasses.
- `method` takes upper-case HTTP methods. `GET` also covers `HEAD`.
- `path` uses `*` for any characters. The leading slash is optional. `admin/*` does not match `/admin` itself, so list `admin` too when you need both.
- With no filter, the responder is asked about every HTTP exception.

A class in `exception` that does not exist or is not an HTTP exception, an unknown `method`, or an empty filter throws `HttpExceptionResponderException` at boot.

`ExceptionRenderer` asks the responders highest `priority` first (default `0`; equal priorities keep module load order); the first non-null response wins, and when every responder passes it renders as usual. Responders run where the exception is rendered, so their response still flows back out through every middleware. Each responder is built through the container the first time an exception matches its filters, so it can inject its dependencies and a responder that never matches is never built. The registry is a `ResettableInterface` service: after a reset (before each request in a long-running worker and in the `marko/testing` test client) the responders are built again, so a responder never keeps state from an earlier request. A class with the attribute that does not implement the interface throws `HttpExceptionResponderException` at boot. Responders are stored in the [route cache](#route-cache) along with the routes.

A `#[Preference]` for `ExceptionRenderer` that declares its own constructor must accept the `HttpExceptionResponderRegistry` and pass it to `parent::__construct()`, or responders are skipped.

#### Custom error pages

Replace `ExceptionRenderer` with a `#[Preference]` to render branded pages. Override `renderHtml()` to change only the HTML output, `renderJson()` for JSON, or `render()` for both:

```php title="app/web/src/Http/BrandedExceptionRenderer.php"
<?php

declare(strict_types=1);

namespace App\Web\Http;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Response;

#[Preference(replaces: ExceptionRenderer::class)]
class BrandedExceptionRenderer extends ExceptionRenderer
{
    protected function renderHtml(
        int $statusCode,
        array $data,
    ): Response {
        return Response::html(
            "<h1>Oops ($statusCode)</h1><p>" . htmlspecialchars($data['message']) . '</p>',
            $statusCode,
        );
    }
}
```

#### Reporting and rendering unexpected exceptions

An unexpected exception is any throwable that is not an `HttpExceptionInterface`. When one is thrown in the middleware pipeline, the bound `UnhandledExceptionHandlerInterface` sees it together with the `Request`:

1. `render()` is called where the exception was thrown. If it returns a response, the exception is reported and the response is sent.
2. If `render()` returns `null`, the exception goes on through the outer middleware. It is reported when it leaves the whole pipeline, and then reaches the global error handler.

So an unexpected exception is reported once, and only when nothing handled it. A middleware that catches an exception and answers the request has handled it: that exception is not reported. The same goes for one that turns it into an HTTP exception. If a middleware wraps an exception in a new one, only the new one is reported, with the first as its previous exception.

With [`marko/log`](/docs/packages/log/#unexpected-exceptions) installed, these exceptions are logged without any configuration.

To send them to a service such as Sentry too, add your reporters in `config/routing.php`. They must implement `Marko\Errors\Contracts\ErrorReporterInterface` from [marko/errors](/docs/packages/errors/), which `marko/routing` only suggests, so install it:

```php title="config/routing.php"
<?php

declare(strict_types=1);

return [
    'error_reporters' => [
        'sentry' => App\Monitoring\SentryReporter::class,
    ],
];
```

- Every reporter has a name, so the entries of packages and of your app are merged. `marko/log` adds one named `log`. A reporter without a name throws `ErrorReporterException`, because a plain list would silently replace the reporters of installed packages.
- The reporters are called in order, each one built through the container.
- To replace a reporter, use its name for another class. To remove one, set it to [`new RemoveKey()`](/docs/packages/config/). An empty array in your app's config removes all of them.
- `ErrorReport::$request` is a `RequestContext`: the method, the path without the query string, and the route as `Controller::action` (or `null` when no route matched). It is `null` outside the pipeline. The path can hold a secret, such as `/reset/{token}`, so check it before you send it on.
- The reporters are read and checked at the first unexpected exception, not at boot. After you configure it, trigger one to see that it works.

`render()` returns `null` by default, so the exception reaches the global error handler as before. To send your own page, extend `UnhandledExceptionHandler` and override `render()`:

```php title="app/web/src/Http/PageUnhandledExceptionHandler.php"
<?php

declare(strict_types=1);

namespace App\Web\Http;

use Marko\Core\Attributes\Preference;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\UnhandledExceptionHandler;
use Throwable;

#[Preference(replaces: UnhandledExceptionHandler::class)]
class PageUnhandledExceptionHandler extends UnhandledExceptionHandler
{
    public function render(
        Throwable $exception,
        Request $request,
    ): ?Response {
        return Response::html('<h1>Something went wrong</h1>', 500);
    }
}
```

The response flows back through the outer middleware, so it gets their headers. A middleware that reacts to exceptions, such as one that rolls back a transaction, now sees a response, as it does for HTTP exceptions.

To replace the whole handler, bind `UnhandledExceptionHandlerInterface` in a `module.php`. The shipped `UnhandledExceptionHandler` is a [fallback](/docs/concepts/dependency-injection/#fallbacks), so a package can bind its own just by being installed. If two installed packages both bind the interface, they conflict until a module of your app binds it too and so chooses one. A handler that does not extend `UnhandledExceptionHandler` does not call the `routing.error_reporters`.

When something goes wrong while reporting:

- A reporter that throws is written to the PHP error log, and the next reporters still run. The original exception is written there too, unless another reporter has already logged it. Then it goes on.
- A reporter that cannot run throws `ErrorReporterException` in place of the original, with the original as its previous exception, and both are logged. That covers a class that does not exist, one that does not implement `ErrorReporterInterface`, one with a missing binding, `marko/errors` not installed, a reporter without a name, and a setting that is not an array.

Not covered: HTTP exceptions (`404`, `422` and so on, which render as above), exceptions thrown before routing, exceptions while a streamed response is being sent, console commands and queue jobs.

### Route Cache

Without a cache, every boot finds routes by reading, tokenizing and loading every PHP file under every module's `src/` --- controllers or not. `marko/routing` declares `RouteCacheContributor` as a [discovery cache contributor](/docs/packages/core/#adding-a-section-to-the-discovery-cache), so `marko discovery:cache` also stores every route: method, path (with any `#[RoutePrefix]` applied), controller, action, middleware, name and `#[WithoutMiddleware]` exclusions, including routes a `#[Preference]` inherits from the controller it replaces. Its `HttpExceptionResponderCacheContributor` stores the discovered [HTTP exception responders](#http-exception-responders) the same way.

A production boot from the cache rebuilds the same routes in the same order, so [precedence](#route-precedence), names and URL generation are unchanged. No source file is scanned, and a controller class loads only when a request matches one of its routes. Excluded middleware is still checked against each route's stack at boot.

In a development environment (`APP_ENV=local`, `development` or `dev`) routes are always discovered live, so a new or changed route attribute takes effect on the next request. In production, run `marko discovery:cache` on every deploy --- see [Deploying to production](/docs/packages/core/#deploying-to-production). Until you do, a route added to an existing controller is not served.

## CLI

Requires [`marko/cli`](/docs/packages/cli/) for the `marko` binary.

### Listing Routes

See all registered routes:

```bash
marko route:list
```

```
METHOD  PATH                    NAME               ACTION                     MIDDLEWARE
GET     /                       home               HelloController::index
GET     /blog                   blog.index         PostController::index
GET     /api/v1/shows/{id:\d+}  api.v1.shows.show  ShowController::show       -SessionMiddleware
GET     /blog/{id}                                 PostController::show
POST    /webhooks/stripe                           WebhookController::stripe  VerifySignature, -SessionMiddleware
```

Paths include any `#[RoutePrefix]`. The MIDDLEWARE column lists route middleware, then excluded middleware prefixed with `-`. Routes are grouped by method (`GET`, `HEAD`, `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`, then any others) and listed in the order the router tries them --- see [Route Precedence](#route-precedence). Automatic HEAD and OPTIONS responses are not listed.

Filter by HTTP method or path:

```bash
marko route:list --method=POST
marko route:list --path=products
marko route:list --method=GET --path=blog
```

## API Reference

### Route Attributes

```php
#[Get(path: '/path', middleware: [], name: null)]
#[Post(path: '/path', name: 'route.name')]
#[Put(path: '/path')]
#[Patch(path: '/path')]
#[Delete(path: '/path')]
#[Head(path: '/path')]
#[Options(path: '/path')]
#[DisableRoute]
#[InheritRoute]                                     // override keeps the parent's route; an override with no route attribute, #[InheritRoute] or #[DisableRoute] throws at boot
#[Middleware(MiddlewareClass::class)]               // class or method; class-string or array
#[WithoutMiddleware(MiddlewareClass::class)]        // class or method; class-string or array
#[RoutePrefix(prefix: '/api', namePrefix: 'api.')] // class only
#[RoutePrefix(config: 'admin.route_prefix')]        // class only; prefix from a config key, before any literal prefix
#[RunsOnUnmatched]                                  // middleware class only; runs on 404/405/automatic OPTIONS
#[RunsInnermost]                                    // global middleware class only; runs after route middleware
```

### ResolvesParameterInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Attributes;

use Marko\Core\Container\ContainerInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteDefinition;
use ReflectionParameter;

interface ResolvesParameterInterface
{
    /** @throws RouteException */
    public function validate(
        ReflectionParameter $parameter,
        RouteDefinition $route,
    ): void;

    /**
     * @param array<string, mixed> $routeParameters
     * @throws Throwable
     */
    public function resolve(
        ReflectionParameter $parameter,
        array $routeParameters,
        Request $request,
        ContainerInterface $container,
    ): mixed;
}
```

Put it on a parameter attribute (`Attribute::TARGET_PARAMETER`). See [Parameter Attributes](#parameter-attributes).

### UrlGeneratorInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Routing;

interface UrlGeneratorInterface
{
    /** @throws UrlGenerationException */
    public function route(
        string $name,
        array $parameters = [],
        bool $absolute = false,
    ): string;
}
```

Bound to `UrlGenerator` as a singleton.

### RedirectorInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Routing\Http\Response;

interface RedirectorInterface
{
    /** @throws UrlGenerationException */
    public function toRoute(
        string $name,
        array $parameters = [],
        int $status = 303,
    ): Response;
}
```

Bound to `Redirector` as a singleton. The parameters are those of `UrlGeneratorInterface::route()`.

### UrlSignerInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Signing;

use DateTimeImmutable;
use Marko\Routing\Http\Request;

interface UrlSignerInterface
{
    public function signedRoute(
        string $name,
        array $parameters = [],
        ?DateTimeImmutable $expiresAt = null,
        bool $absolute = true,
    ): string;
    /** @throws UrlSigningException|InvalidBaseUrlException */
    public function sign(
        string $url,
        ?DateTimeImmutable $expiresAt = null,
    ): string;
    public function hasValidSignature(Request $request): bool;
    /** @throws InvalidSignatureException */
    public function assertValidSignature(Request $request): void;
}
```

Bound to `HmacUrlSigner` as a singleton. `InvalidSignatureException::invalid()` and `::expired()` build the two 403 errors, and `isExpired()` tells them apart.

### RouteCollection

```php
<?php

declare(strict_types=1);

namespace Marko\Routing;

class RouteCollection
{
    public function named(string $name): ?RouteDefinition;
    public function names(): array;
    public function inMatchOrder(): array;
    public function byMethod(string $method): array;
    public function all(): array;
}
```

### RouteDefinition

Each route is a `readonly` value object. Every constructor argument is a string or a list of strings (`method`, `path`, `controller`, `action`, `middleware`, `name`, `withoutMiddleware`). The path already includes any prefix. Everything else (`parameters`, `constraints`, `catchAll`, `regex`) is derived from the path.

```php
public function satisfiesConstraint(
    string $parameter,
    string $value,
): bool;
public function acceptsValue(
    string $parameter,
    string $value,
): bool; // the decoded-value rules the matcher and URL generator apply
/**
 * @param array<int, string> $middleware
 * @param array<int, string> $withoutMiddleware
 */
public function withMiddleware(
    array $middleware,
    array $withoutMiddleware,
): static; // a copy of the route with another middleware stack and exclusion list
```

`RouteDiscovery::inheritedActionMiddleware(string $className, string $action)` returns `['middleware' => [...], 'withoutMiddleware' => [...]]`, the stack an override of that action inherits from its ancestors.

### ControllerAttributeReader

Resolves a route-guard attribute across the controller's class hierarchy: the method-level attribute from the nearest class (child first) that declares the action with it, otherwise the class-level attribute from the nearest class carrying it. Returns `null` when none is found.

```php
<?php

declare(strict_types=1);

namespace Marko\Routing;

class ControllerAttributeReader
{
    public function first(
        string $controller,
        string $action,
        string $attributeClass,
    ): ?object;
}
```

### SafePath

```php
public static function join(
    string $base,
    string $relative,
): string; // throws UnsafePathException (404) on an absolute path, NUL byte or escape
```

### Request

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

class Request
{
    public function method(): string;
    public function path(): string;
    public function query(
        ?string $key = null,
        mixed $default = null,
    ): mixed;
    public function post(
        ?string $key = null,
        mixed $default = null,
    ): mixed;
    public function cookie(
        ?string $key = null,
        mixed $default = null,
    ): mixed;
    public function body(): string;
    public function isJson(): bool;
    public function wantsJson(): bool;
    public function json(
        ?string $key = null,
        mixed $default = null,
    ): mixed;
    public function input(
        ?string $key = null,
        mixed $default = null,
    ): mixed;
    public function file(string $key): ?UploadedFile;
    public function files(?string $key = null): array;
    public function hasFile(string $key): bool;
    public function header(
        string $name,
        ?string $default = null,
    ): ?string;
    public function headers(): array;
    public function server(string $key): ?string;
    public function ip(): ?string;
    public function scheme(): string;
    public function isSecure(): bool;
    public function host(): ?string;
    public function withRoute(
        string $controller,
        string $action,
    ): self;
    public function controller(): ?string;
    public function action(): ?string;
    public static function fromGlobals(): self;
}
```

`ip()` returns the visitor's address: the one a [trusted proxy](#behind-a-proxy) reports, else `REMOTE_ADDR` from the server bag. `server('REMOTE_ADDR')` always returns the address that connected, the proxy's behind one. `scheme()` returns `https` or `http`: behind a trusted proxy the scheme it reports, else `https` when `HTTPS` is set and not `off` or `REQUEST_SCHEME` is `https`, else `http`. `isSecure()` is `scheme() === 'https'`. `host()` returns the host the visitor asked for, with its port as sent: behind a trusted proxy the host it reports, else the `Host` header, else `SERVER_NAME`. `cookie()` reads from the request's `$_COOKIE` bag and mirrors the signature of `query()` and `post()`. `withRoute()` returns a new immutable `Request` with the matched controller class and action method attached; `controller()` and `action()` retrieve them. The router attaches route context before invoking middleware, which allows middleware (such as `AdminAuthMiddleware`) to inspect which controller method is handling the request. `withRoute()` carries the uploaded files and the body (read or not) through unchanged.

| Method | Description |
| --- | --- |
| `isJson()` | `true` when `Content-Type` is `application/json` or ends in `+json` (e.g. `application/vnd.api+json`) |
| `wantsJson()` | `true` when the response should be JSON, by the [JSON or HTML](#json-or-html) rule |
| `json($key, $default)` | The decoded JSON body, or one value from it by dot-notation key (`user.email`). Returns `[]` / `$default` for non-JSON requests and empty bodies. Throws `MalformedJsonException` for a malformed body |
| `input($key, $default)` | The JSON body for JSON requests, form data otherwise, then the query string. With no key, the query string merged with the body (body values win). Throws `RequestBodyTooLargeException` (`413`) over `post_max_size` |
| `file($key)` | One `UploadedFile`, or `null`. Dot-notation for nested fields. Throws `UploadedFileException` when the field holds several files, and `RequestBodyTooLargeException` (`413`) when the body is over `post_max_size` |
| `files($key)` | With no key, every uploaded file keyed like its form field. With a key, that field's files as a list. Throws `RequestBodyTooLargeException` (`413`) over `post_max_size` |
| `hasFile($key)` | Whether at least one file was uploaded for the field (check `isValid()` before using it). Throws `RequestBodyTooLargeException` (`413`) over `post_max_size` |
| `copyBodyTo($target)` | Copies the raw body into an open, writable stream in chunks and returns the bytes written. See [Streaming a Raw Body](#streaming-a-raw-body) |
| `bodyStream()` | The raw body as a readable stream. Only the declared length is checked |

The constructor accepts a `files` argument (`array<string, UploadedFile|array>`), so a request with uploads can be built without superglobals. Its `body` argument takes a string or a `RequestBody`.

The body is read lazily. `fromGlobals()` does not read `php://input`: `body()`, `json()` and `input()` on a JSON request read it on first access, once, and the clone from `withRoute()` shares it. A request whose body is never read --- a form post, a multipart upload, a `GET` --- never copies it into memory. `copyBodyTo()` and `bodyStream()` serve the body without making it a string; after `body()` was read, they serve that string. When a request declares a `Content-Length` over `post_max_size`, the body is never read. `body()`, `post()`, `input()`, `file()`, `files()` and `hasFile()` throw `RequestBodyTooLargeException`, and the pipeline renders a `413`. For a POST, PHP has already discarded `$_POST` and `$_FILES`, so there is nothing valid to return. Nothing is thrown until one of these methods is called. `query()`, `header()`, `cookie()`, `server()` and `json()` on a non-JSON request do not throw. An oversized upload never exhausts `memory_limit`.

An [HTTP exception responder](#http-exception-responders) that answers this `413` must not read the form fields or files, because that throws again.

The `post_max_size` limit applies to every method, so a `PUT`, `PATCH`, `DELETE` or a `GET` with a body over it is answered with the same `413`. The read stops at the limit even when the request has no `Content-Length`. Urlencoded `PUT`, `PATCH` and `DELETE` bodies are parsed on first access, not while the request is built.

> **Upgrading:** a `PUT`, `PATCH` or `DELETE` body over `post_max_size` now gets a `413`. Raise `post_max_size` if your API accepts larger bodies.

```php
use Marko\Routing\Http\RequestBody;

RequestBody::fromString(string $contents): self;
RequestBody::fromStream(string $uri, int $declaredLength = 0, int $maxLength = 0): self; // read on first access; 0 = no limit
RequestBody::fromResource(mixed $resource, int $declaredLength = 0, int $maxLength = 0): self; // an open readable stream, rewound for each read when seekable
RequestBody::fromGlobals(array $server): self;   // php://input, limited to post_max_size for every method
public function contents(): string;              // throws RequestBodyTooLargeException over the limit
public function copyTo(mixed $target): int;      // chunked copy into a writable stream; throws RequestBodyTooLargeException past the limit, RequestBodyStreamException on a stream fault
public function stream(): mixed;                 // a readable stream of the body
public function exceedsLimit(): bool;            // checks the declared length without reading
public function ensureWithinLimit(): void;       // throws RequestBodyTooLargeException when the declared length is over the limit; never reads the body
```

`Request::fromGlobals()` normalizes `$_FILES`, including PHP's inverted `name[]` / `name[key]` layout for multi-file and nested inputs, and leaves out inputs submitted without a file (`UPLOAD_ERR_NO_FILE`).

### UploadedFile

```php
use Marko\Routing\Http\UploadedFile; // implements Marko\Core\Contracts\UploadedFileInterface

public function __construct(
    string $tempPath,
    string $clientFilename,
    string $clientMediaType,
    int $size,
    int $error = UPLOAD_ERR_OK,
)

public function clientFilename(): string;
public function clientMediaType(): string;
public function size(): int;
public function error(): int;
public function tempPath(): string;
public function isValid(): bool;
public function isMoved(): bool;
public function moveTo(string $targetPath): void;
public function stream(): mixed; // resource
public function contents(): string;
public function mimeType(): string;
public function guessExtension(): ?string;
```

`clientFilename()` and `clientMediaType()` are whatever the client sent --- never use them as a storage path or to decide what a file is. `mimeType()` detects the real type from the contents with `finfo`, and `guessExtension()` maps it to an extension (`null` when unknown). `isValid()` is `true` only for a successful upload (`UPLOAD_ERR_OK`) that has not been moved yet. `moveTo()` uses `move_uploaded_file()` under a web SAPI (PHP-FPM, Apache) and `rename()` elsewhere (CLI, tests, RoadRunner workers), and can be called once. Moving twice, moving a failed upload, moving into a missing directory, or reading a moved file throws `UploadedFileException` with the reason and a fix (for a failed upload, the `UPLOAD_ERR_*` name and the `php.ini` setting to change).

### Response

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

class Response
{
    public function __construct(
        string $body = '',
        int $statusCode = 200,
        array $headers = [],
    );

    public function body(): string;
    public function statusCode(): int;
    public function headers(): array;
    public function cookies(): array;
    public function headerLines(): array;
    public function send(): void;
    public static function json(
        mixed $data,
        int $statusCode = 200,
    ): self;
    public static function html(
        string $html,
        int $statusCode = 200,
    ): self;
    public static function redirect(
        string $url,
        int $statusCode = 302,
    ): self;
    public function withHeader(
        string $name,
        string $value,
    ): static;
    public function withHeaders(array $headers): static;
    public function withStatus(int $statusCode): static;
    public function withCookie(Cookie $cookie): static;
    public function withoutBody(): static;
    public function isBodyOmitted(): bool;
}
```

`withoutBody()` empties the body and marks it omitted, keeping status, headers, cookies and the concrete class; the router applies it to every HEAD response. `send()` emits the status and headers through the protected `sendHeaders()` (each regular header replaces any earlier one of the same name, while every cookie gets its own `Set-Cookie` header, so several cookies on one response all reach the client), then calls `sendBody()` for a `StreamedResponseInterface` whose body is not omitted, or echoes `body()` otherwise.

`cookies()` returns the `Cookie` instances attached to the response; `headerLines()` returns the raw `"Name: value"` lines followed by one `Set-Cookie:` line per cookie, without making any SAPI calls --- `send()` uses it internally, and it's also useful for testing. `withHeader()` and `withHeaders()` merge into the existing headers (`withHeaders()` merges its argument over the current set). `withCookie()` replaces an existing cookie that matches on `(name, path, domain)`, or appends a new one otherwise. Every `with*()` method is marked `#[\NoDiscard]` and returns a clone via PHP's `clone` operator rather than `new static(...)`, so a `Response` subclass such as `StreamingResponse` survives decoration intact --- see [Decorating Responses](#decorating-responses). `Response` is deliberately not a `readonly class` for this reason: immutability is enforced by API design (private properties, no setters) rather than the `readonly` keyword.

`json()`, `html()`, and `redirect()` construct with `new self()`, not `new static()`, since a subclass such as `StreamingResponse` has a different constructor signature and cannot accept `(body:, statusCode:, headers:)`.

### StreamedResponseInterface and AbstractStreamedResponse

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

interface StreamedResponseInterface
{
    public function sendBody(): void;                                           // write the body to output
    public function withOutputStreamer(OutputStreamer $outputStreamer): static; // copy that writes through another streamer
}

abstract class AbstractStreamedResponse extends Response implements StreamedResponseInterface
{
    public function __construct(
        int $statusCode = 200,
        array $headers = [],
    );
    public function withOutputStreamer(OutputStreamer $outputStreamer): static;
    protected function outputStreamer(): OutputStreamer;
}
```

### OutputStreamer

```php
use Marko\Routing\Http\OutputStreamer;

public function prepare(): void;              // drain output buffers, implicit flush, no time limit
public function write(string $chunk): bool;   // echo + flush; false once the client disconnected
public function connectionAborted(): bool;
```

### StreamedResponse

```php
use Marko\Routing\Http\StreamedResponse;

public function __construct(
    callable $callback,
    int $statusCode = 200,
    array $headers = [],
); // callable(OutputStreamer): void
```

### FileResponse and FileResponseFactory

```php
use Marko\Routing\Http\FileResponse;
use Marko\Routing\Http\FileResponseFactory;

// FileResponse extends AbstractStreamedResponse
public static function fromSource(
    Request $request,
    FileSourceInterface $fileSource,
    ?FileOffload $fileOffload = null,
): FileResponse; // throws RangeNotSatisfiableException (416)
public function withDisposition(ContentDisposition $contentDisposition): static;
public function fileSource(): FileSourceInterface;
public function byteRange(): ?ByteRange;     // the range being served, null for a full body

// FileResponseFactory applies routing.file_offload
public function fromSource(
    Request $request,
    FileSourceInterface $fileSource,
): FileResponse;
```

### File Sources

```php
use Marko\Routing\File\FileSourceInterface;
use Marko\Routing\File\FilesystemFileSource;
use Marko\Routing\File\LocalFileSource;

interface FileSourceInterface
{
    public function size(): int;
    public function lastModified(): int;
    public function mimeType(): string;
    public function filename(): string;
    public function stream(
        int $offset = 0,
        ?int $length = null,
    ): iterable; // iterable<string>
}

new LocalFileSource(string $path);                                      // throws FileResponseException when missing/unreadable; path(): string
new FilesystemFileSource(FilesystemInterface $filesystem, string $path); // needs marko/filesystem
```

Both read through `Marko\Routing\File\ResourceChunkReader`, which reads a byte range of a stream resource in 64 KB chunks and closes it.

### ByteRange and ConditionalRequest

```php
use Marko\Routing\Http\ByteRange;
use Marko\Routing\Http\ConditionalRequest;

public static function fromHeader(
    ?string $range,
    int $size,
): ?ByteRange; // null: no header, other unit, multi-range
public function start(): int;
public function end(): int;                      // inclusive
public function length(): int;
public function contentRange(int $size): string; // "bytes 0-99/1234"

public static function fromRequest(Request $request): ConditionalRequest;
public static function etagFor(
    int $size,
    int $lastModified,
): string; // W/"<size hex>-<mtime hex>"
public static function httpDate(int $timestamp): string;
public function isNotModified(
    string $etag,
    int $lastModified,
): bool;
public function allowsRange(
    string $etag,
    int $lastModified,
): bool;
```

### ContentDisposition

```php
use Marko\Routing\Http\ContentDisposition;
use Marko\Routing\Http\DispositionType;

public static function inline(?string $filename = null): ContentDisposition;
public static function attachment(?string $filename = null): ContentDisposition;
public static function fromHeader(string $value): ContentDisposition;
public function type(): DispositionType;       // DispositionType::Inline or DispositionType::Attachment
public function filename(): ?string;
public function toHeaderValue(): string;
```

### FileOffload

```php
use Marko\Routing\Http\FileOffload;

public function __construct(
    string $header,
    array $prefixMap = [],
); // 'X-Sendfile' or 'X-Accel-Redirect'
public function header(): string;
public function headerValueFor(string $path): string;
```

`RoutingConfig::fileOffload()` returns the configured `FileOffload`, or `null` when `routing.file_offload.header` is empty.

`RoutingConfig::errorReporters()` returns the `routing.error_reporters` map (name => class), or `[]` when no config file sets it. It throws `ConfigException` when the setting is not an array.

### Cookie

```php
use Marko\Routing\Http\Cookie;
use Time\Duration;

public function __construct(
    string $name,
    string $value = '',
    ?int $expires = null,
    ?string $path = null,
    ?string $domain = null,
    bool $secure = false,
    bool $httpOnly = false,
    ?string $sameSite = null,
    ?Duration $maxAge = null,
)

public function name(): string;
public function value(): string;
public function expires(): ?int;
public function path(): ?string;
public function domain(): ?string;
public function secure(): bool;
public function httpOnly(): bool;
public function sameSite(): ?string;
public function maxAge(): ?Duration;
public function toSetCookieString(): string;
```

`value()` returns the raw value, before the URL-encoding applied in the `Set-Cookie` line.

`expires: null` or `expires: 0` omits the `Expires` attribute, producing a browser-session cookie. `maxAge` (a `Duration`) adds `Max-Age=` after `Expires`, in whole seconds rounded up; `maxAge()` returns it as given, and a zero or negative value is sent as `Max-Age=0`, which deletes the cookie. No `Expires` is derived from `maxAge`. The value passed to `toSetCookieString()` is `rawurlencode()`d. The constructor throws `CookieException` for an invalid cookie name (control characters, whitespace, or separator characters such as `( ) < > @ , ; : \ " / [ ] ? = { }`), and also throws when `sameSite` is `'None'` without `secure: true`.

### MiddlewareInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Routing\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

interface MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response;
}
```

### ActiveRequest

`Marko\Routing\Http\ActiveRequest` says whether an HTTP request is being handled and which one. A guard uses it to tell a console command or queue job (no request) from a request whose own middleware has not run yet. The router sets it in `handle()` before any middleware runs, for matched and unmatched routes alike. It is not cleared when `handle()` returns, because a streamed response is sent after that. `RequestStateResetter` clears it before the next request, like every `ResettableInterface` instance. `RoutingBootstrapper` registers the shared instance.

```php
public function begin(Request $request): void; // called by the Router
public function get(): ?Request;               // the request as the router received it
public function isActive(): bool;
public function reset(): void;
```

### HttpException

```php
use Marko\Routing\Exceptions\HttpException;
use Time\Duration;

public function __construct(
    int $statusCode,             // 400-599, otherwise InvalidArgumentException
    string $message = '',        // defaults to the reason phrase
    array $headers = [],
    array $data = [],            // extra client-safe body fields
    string $context = '',
    string $suggestion = '',
    ?Throwable $previous = null,
)

public static function badRequest(string $message = ''): self;
public static function unauthorized(string $message = ''): self;
public static function forbidden(string $message = ''): self;
public static function notFound(string $message = ''): self;
public static function methodNotAllowed(
    array $allowedMethods,
    string $message = '',
): self;
public static function conflict(string $message = ''): self;
public static function tooManyRequests(
    ?Duration $retryAfter = null,
    string $message = '',
): self;
```

`tooManyRequests()` sends `Retry-After` in whole seconds, rounded up. A negative `Duration` throws `InvalidDurationException`.

`HttpException` implements `Marko\Core\Exceptions\HttpExceptionInterface`:

```php
<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Throwable;

interface HttpExceptionInterface extends Throwable
{
    public function getStatusCode(): int;
    public function getHeaders(): array;       // array<string, string>
    public function getResponseData(): array;  // client-safe; `message` is the human-readable text
}
```

### ExceptionRenderer

```php
use Marko\Routing\Http\ExceptionRenderer;

public function __construct(?HttpExceptionResponderRegistry $responders = null);
public function render(
    HttpExceptionInterface $exception,
    Request $request,
): Response; // asks the responders first
protected function renderJson(
    int $statusCode,
    array $data,
): Response;
protected function renderHtml(
    int $statusCode,
    array $data,
): Response;
```

`Marko\Routing\Http\HttpStatus::reasonPhrase(int $statusCode): string` returns the standard reason phrase (`419` → `Page Expired`).

### HttpExceptionResponderInterface

```php
use Marko\Routing\Http\HttpExceptionResponderInterface;

public function respond(
    HttpExceptionInterface $exception,
    Request $request,
): ?Response; // null passes
```

Register an implementation with `#[HttpExceptionResponder]` (`Marko\Routing\Attributes\HttpExceptionResponder`):

```php
use Marko\Routing\Attributes\HttpExceptionResponder;

public function __construct(
    public int $priority = 0,
    public string|array|null $exception = null, // a class or interface, or a list of them
    public string|array|null $method = null,    // an HTTP method, or a list
    public string|array|null $path = null,      // a path pattern, or a list
);
```

### HttpExceptionResponderRegistry

The discovered responders, highest priority first. `RoutingBootstrapper` registers it in the container. It implements `ResettableInterface`: `reset()` forgets the built responders, and the next exception builds them again.

```php
use Marko\Routing\Http\HttpExceptionResponderRegistry;

public function responders(): array; // list<HttpExceptionResponderInterface>, all of them, builds each
public function respond(
    HttpExceptionInterface $exception,
    Request $request,
): ?Response; // first matching responder's response, or null
public function reset(): void; // forget the built responders
```

### UnhandledExceptionHandlerInterface

```php
use Marko\Routing\Http\UnhandledExceptionHandlerInterface;

public function report(
    Throwable $exception,
    Request $request,
): void;
public function render(
    Throwable $exception,
    Request $request,
): ?Response; // null sends the exception on to the global error handler
```

The pipeline calls `render()` once for each unexpected exception, at the depth where it was thrown. It calls `report()` once: right after `render()` returned a response, or else when the exception leaves the whole pipeline. An exception that a middleware catches and answers is not reported. Anything the handler throws is logged and the original exception goes on, except `ErrorReporterException`, which leaves the pipeline in its place.

### UnhandledExceptionHandler

The default implementation, the [fallback](/docs/concepts/dependency-injection/#fallbacks) for the interface. `report()` calls the `routing.error_reporters` with an `ErrorReport` that carries a `RequestContext`. `render()` returns `null`. Replace it with `#[Preference(replaces: UnhandledExceptionHandler::class)]` and override `render()`.

```php
use Marko\Routing\Http\UnhandledExceptionHandler;

public function __construct(
    ContainerInterface $container,
    RoutingConfig $routingConfig,
    ClockInterface $clock,
);
```

A subclass with its own constructor must pass these three to `parent::__construct()`.

### ErrorReporterException

`Marko\Routing\Exceptions\ErrorReporterException` extends `MarkoException`. It is thrown when a configured reporter cannot run: the class does not exist, does not implement `ErrorReporterInterface`, cannot be built by the container, it has no name, `marko/errors` is missing, or `error_reporters` is not an array. `getPrevious()` is the exception that should have been reported.

### PathPattern

Matches a request path against a pattern where `*` stands for any characters, slashes included. The leading slash is ignored on both sides.

```php
use Marko\Routing\PathPattern;

public static function matches(
    string $pattern,
    string $path,
): bool;
```

### Parameter Resolution

The router binds each controller method parameter from, in order: an attribute that resolves it (`ResolvesParameterInterface`, see [Parameter Attributes](#parameter-attributes)) → a `Request` type hint → an input attribute (`#[FromQuery]`, `#[FromBody]`, `#[FromInput]`) → a route path param of the same name → the container, for class and interface types (never for an enum: enums are values, not services) → the default value → `null` for a nullable type. Request input never binds a parameter without an attribute (see [Binding Request Input](#binding-request-input)). Values are converted strictly to `int`, `float`, `bool`, `string`, `array` or a backed enum, and a value that does not fit renders a `400`. A required attributed parameter with no value throws `InvalidRouteParameterException`, and a malformed JSON body throws `MalformedJsonException`; both implement `HttpExceptionInterface` and the pipeline renders them as a `400` response (see [Errors and HTTP Exceptions](#errors-and-http-exceptions)). Route path literals containing dots or other regex metacharacters are matched literally (via `preg_quote`). The raw path is matched first and each parameter value is URL-decoded once afterwards; a decoded value with a `/` (outside a catch-all), a `.`/`..` segment or a NUL byte does not match (see [Parameter Values and Filesystem Paths](#parameter-values-and-filesystem-paths)).

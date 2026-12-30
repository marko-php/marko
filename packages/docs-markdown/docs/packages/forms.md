---
title: marko/forms
description: Server-rendered form round trips --- redirect back with flashed validation errors and old input, plus csrf_field(), old() and errors() template helpers.
---

Server-rendered form round trips for Marko. A form posts, validation fails, the user is redirected back, and the form shows each field's errors with the previous input filled in. `marko/forms` provides each step once: the `ValidationErrorResponder`, next-request storage for the errors and old input, and template helpers that work in Latte and Twig alike. The `ExpiredCsrfTokenResponder` does the same round trip for a form posted with an expired CSRF token, and is off until you turn it on.

Installing the package is the opt-in: every route that throws `ValidationException` for an HTML request gets the redirect back. JSON requests are left alone and keep getting the `422` response from [marko/validation](/docs/packages/validation/#throw-on-failure).

## Installation

```bash
composer require marko/forms
```

It needs a session driver ([marko/session-file](/docs/packages/session-file/) or [marko/session-database](/docs/packages/session-database/)) and a view driver ([marko/view-latte](/docs/packages/view-latte/) or [marko/view-twig](/docs/packages/view-twig/)). The template helpers need no engine-specific setup.

## Configuration

```php title="config/forms.php"
<?php

declare(strict_types=1);

return [
    // Input fields that are never flashed back into the form after a failed
    // submission. Dot paths reach nested fields (for example 'user.password').
    // The CSRF token and uploaded files are never flashed either.
    'never_flash' => [
        'password',
        'password_confirmation',
        'current_password',
    ],

    // Where ValidationErrorResponder and ExpiredCsrfTokenResponder send the
    // user when the request has no Referer, or one from another origin. Must
    // be a path on this site.
    'fallback_redirect' => '/',

    // A form posted with an expired CSRF token.
    'csrf_expired' => [
        // false answers with the bare 419 page. true sends the user back to the
        // form (303) with the message below, and the old input when the post
        // came from this site. JSON requests always get the 419.
        'redirect' => false,

        // Shown on the form as an error under the '_token' key. Must not be empty.
        'message' => 'Your session expired. Please try again.',
    ],
];
```

These are the defaults. Your own file only needs the keys you change. `fallback_redirect` must start with a single `/`; anything else (a full URL, `//host`) stops the boot. So does a `never_flash` entry that is blank or not a string. A blank `csrf_expired.message` throws `FormsException` when the message is used.

## Usage

### A Complete Form

The controller validates with `validateOrFail()`. On success it redirects as usual. On failure `ValidationErrorResponder` turns the `ValidationException` into the redirect back; the controller needs nothing extra:

```php title="app/account/src/Controller/RegisterController.php"
<?php

declare(strict_types=1);

namespace App\Account\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\View\ViewInterface;

class RegisterController
{
    public function __construct(
        private ViewInterface $view,
        private ValidatorInterface $validator,
        private RedirectorInterface $redirector,
    ) {}

    #[Get('/register')]
    public function show(): Response
    {
        return $this->view->render('account::register');
    }

    #[Post('/register')]
    public function store(
        Request $request,
    ): Response {
        $this->validator->validateOrFail($request->post(), [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        // ...create the account

        return $this->redirector->toRoute('welcome');
    }
}
```

`welcome` is the name of the route for the next page, set with `#[Get('/welcome', name: 'welcome')]`. `toRoute()` answers with a `303`, so the browser loads that page with a `GET`. See [Named Routes](/docs/packages/routing/#named-routes-and-url-generation).

The template prints the CSRF field, each field's first error, and the old input:

```latte title="app/account/resources/views/register.latte"
<form method="post" action="/register">
    {csrf_field()}

    <label>Name <input name="name" value={old('name')}></label>
    {if $errors->has('name')}<p class="error">{$errors->first('name')}</p>{/if}

    <label>Email <input name="email" type="email" value={old('email')}></label>
    {if $errors->has('email')}<p class="error">{$errors->first('email')}</p>{/if}

    <label>Password <input name="password" type="password"></label>
    <label>Confirm <input name="password_confirmation" type="password"></label>
    {if $errors->has('password')}<p class="error">{$errors->first('password')}</p>{/if}

    <button>Create account</button>
</form>
```

The same template in Twig:

```twig title="app/account/resources/views/register.twig"
<form method="post" action="/register">
    {{ csrf_field() }}

    <label>Name <input name="name" value="{{ old('name') }}"></label>
    {% if errors.has('name') %}<p class="error">{{ errors.first('name') }}</p>{% endif %}

    <label>Email <input name="email" type="email" value="{{ old('email') }}"></label>
    {% if errors.has('email') %}<p class="error">{{ errors.first('email') }}</p>{% endif %}

    <label>Password <input name="password" type="password"></label>
    <label>Confirm <input name="password_confirmation" type="password"></label>
    {% if errors.has('password') %}<p class="error">{{ errors.first('password') }}</p>{% endif %}

    <button>Create account</button>
</form>
```

The password fields are never refilled: `password` and `password_confirmation` are in `never_flash`.

### Testing a Form

The [HTTP test client](/docs/packages/testing/#flashed-validation-errors-and-old-input) asserts on the flashed errors and old input through `FlashedFormStateInterface`, without consuming them. `marko/forms` installs [marko/security](/docs/packages/security/), whose CSRF check answers a `POST` without a token with a `419` (unless [the expired token redirect](#expired-csrf-tokens) is on). Load the form first, then call [`withCsrfToken()`](/docs/packages/testing/#csrf-protection), which sends the token with every later `POST`:

```php
it('sends the registration form back with errors', function (): void {
    $this->http->get('/register');

    $this->http->withCsrfToken()->post('/register', [
        'name' => '',
        'email' => 'not-an-email',
        'password' => 'short',
    ])
        ->assertRedirect()
        ->assertSessionHasErrors(['name', 'email', 'password' => 'at least 12'])
        ->assertSessionHasInput('email', 'not-an-email')
        ->assertSessionMissingInput('password');
});
```

### What the Responder Does

`ValidationErrorResponder` is an [HTTP exception responder](/docs/packages/routing/#http-exception-responders): the routing pipeline asks it before rendering an HTTP exception. When a controller or middleware throws `ValidationException`, it:

1. Passes (returns `null`) if the request wants JSON ([`Request::wantsJson()`](/docs/packages/routing/#json-or-html)) or sends a JSON body (`Request::isJson()`), so API clients get the `422` JSON response.
2. Flashes the errors and `$request->post()` for the next request, leaving out the `_token` CSRF field, uploaded files and every `never_flash` field.
3. Redirects with `303 See Other` to the `Referer` --- only when its host, read as a browser reads it, has the request's host and port --- and otherwise to `fallback_redirect`. A redirect to the Referer is always a local path: only the Referer's path and query are used.

The request's host is `Request::host()`: behind a proxy listed in `routing.trusted_proxies`, the visitor's host, see [Behind a Proxy](/docs/packages/routing/#behind-a-proxy). The scheme is not compared, so a site behind a TLS-terminating proxy (the app sees `http`, the browser sends an `https` Referer) still redirects back. A Referer from another host, another port, or with a non-HTTP scheme goes to the fallback.

It also passes on a route without a session (one that excludes `SessionMiddleware`), so a stateless route keeps the `422` response, and on every other HTTP exception. The redirect is built at the depth the exception was thrown, so it still flows back out through every middleware: `SessionMiddleware` saves the flashed state, and headers added by outer middleware are kept.

To handle validation failures differently, register your own responder with a higher priority, or replace this one with a `#[Preference]`.

### Expired CSRF Tokens

A form that sits open until the session expires posts a stale token. By default the user sees the bare `419` page. To send them back to the form instead, turn on the redirect:

```php title="config/forms.php"
<?php

declare(strict_types=1);

return [
    'csrf_expired' => [
        'redirect' => true,
    ],
];
```

`ExpiredCsrfTokenResponder` then turns the `CsrfTokenMismatchException` into a `303` back to the form. The form gets one error under the key `_token` (`ExpiredCsrfTokenResponder::ERROR_KEY`) and the old input, without the token, uploaded files and `never_flash` fields. Print the error with one line in the template:

```latte
{if $errors->has('_token')}<p class="error">{$errors->first('_token')}</p>{/if}
```

The same line in Twig:

```twig
{% if errors.has('_token') %}<p class="error">{{ errors.first('_token') }}</p>{% endif %}
```

JSON requests and routes without a session keep the `419`.

Before you turn it on, know that:

- A missing token counts as an expired one. A form without `csrf_field()`, or a webhook route without [`#[WithoutMiddleware(CsrfMiddleware::class)]`](/docs/packages/security/), then gets the redirect instead of a `419`.
- A form that does not print the `_token` error sends the user back without a word, so print it in every form. The login page of the [admin panel](/docs/packages/admin-panel/) does. If you replaced its template, add the line there.

A failed CSRF check may be a forged cross-site post, so the old input is flashed only when the `Referer` has the request's host and port, the same rule as `ValidationErrorResponder`. Otherwise the user goes to `fallback_redirect` with the message and no input. Show the message on that page too.

To translate the message, replace the responder with a `#[Preference]` that overrides `message()`. The class is `readonly`, so the subclass must be too:

```php title="app/account/src/Forms/TranslatedExpiredCsrfTokenResponder.php"
<?php

declare(strict_types=1);

namespace App\Account\Forms;

use Marko\Core\Attributes\Preference;
use Marko\Forms\ExpiredCsrfTokenResponder;

#[Preference(replaces: ExpiredCsrfTokenResponder::class)]
readonly class TranslatedExpiredCsrfTokenResponder extends ExpiredCsrfTokenResponder
{
    protected function message(): string
    {
        return 'Ihre Sitzung ist abgelaufen. Bitte versuchen Sie es erneut.';
    }
}
```

Or leave `message` alone and print your own text in the template when `$errors->has('_token')`.

### Template Helpers

`FormTemplateFunctionProvider` adds four functions to every template, in every engine:

| Function | Returns |
|----------|---------|
| `csrf_field()` | `<input type="hidden" name="_token" value="...">`, printed unescaped (the token inside is escaped) |
| `csrf_token()` | The CSRF token, escaped like any value --- for a `<meta>` tag or JavaScript |
| `old(field, default)` | The flashed input at a dot path (`'address.city'`, `'items.0.sku'`), or `default` |
| `errors()` | The flashed `ValidationErrors` |

`FormViewDataProvider` shares two variables with every render:

| Variable | Type | Latte | Twig |
|----------|------|-------|------|
| `$errors` | `ValidationErrors` | `{$errors->first('email')}` | `{{ errors.first('email') }}` |
| `$old` | `OldInput` | `{$old['email']}`, `{$old['address.city']}` | `{{ old.email }}`, `{{ old['address.city'] }}` |

Old values are escaped like any other output. `$old` is read-only array access; a missing field reads as `null`. Data passed to `render()` under the key `errors` or `old` wins over the shared value. `ValidationErrors` has `has()`, `first()`, `get()`, `all()`, `keys()`, `isEmpty()` and `count()` --- see [marko/validation](/docs/packages/validation/#validationerrors).

The helpers read the state of the request the user was redirected to. On a request where no session was started --- a visitor without a session cookie, a CLI render, a queued mail --- they see no errors and no old input, and never start a session just to look.

### Flashing Manually

To flash errors and input without a `ValidationException`, for example after a check that does not go through the validator, use `FlashedFormStateWriter`:

```php
use Marko\Forms\FlashedFormStateWriter;
use Marko\Routing\RedirectorInterface;
use Marko\Validation\Validation\ValidationErrors;

public function __construct(
    private FlashedFormStateWriter $flashedFormStateWriter,
    private RedirectorInterface $redirector,
) {}

// ...
$this->flashedFormStateWriter->flash(
    new ValidationErrors(['coupon' => ['This coupon has expired.']]),
    $request->post(),
);

return $this->redirector->toRoute('checkout'); // the name of the route that shows the form
```

It applies the same exclusions as the responder: `_token`, uploaded files and `never_flash` fields are left out.

### Reading Flashed State

Code that needs the errors or old input outside a template reads them through [`FlashedFormStateInterface`](/docs/packages/validation/#flashedformstateinterface). It is the only reader: the view helpers, the [Inertia](/docs/packages/inertia/#validation-errors) `errors` prop and test assertions all use it, and none of them knows the storage keys.

```php
use Marko\Validation\Contracts\FlashedFormStateInterface;

public function __construct(
    private FlashedFormStateInterface $flashedFormState,
) {}

if ($this->flashedFormState->hasErrors()) {
    $emailError = $this->flashedFormState->errors()->first('email');
    $city = $this->flashedFormState->old('address.city', '');
}
```

Reading never consumes the state. It is stored with [next-request flash data](/docs/packages/session/#next-request-flash-data), so it is available on exactly the request after the failed submission and gone on the one after that, whether or not anything read it.

## Errors

| Exception | When |
|-----------|------|
| `FormsException` | At boot: a `never_flash` entry is blank, or `fallback_redirect` is not a local path. Later: `csrf_expired.message` is blank when it is used, or a template writes to `$old` |
| `InvalidFlashDataException` | The flashed input holds an object other than an uploaded file (from [marko/session](/docs/packages/session/#exceptions)) |
| `ConfigException` | At boot: one of the four `forms` keys is missing (`ConfigNotFoundException`) or has the wrong type, or a `never_flash` entry is not a string |

## API Reference

### ValidationErrorResponder

`#[HttpExceptionResponder]` that redirects a failed HTML form back with its errors and old input flashed.

```php
use Marko\Forms\ValidationErrorResponder;

public function respond(
    HttpExceptionInterface $exception,
    Request $request,
): ?Response;
```

### ExpiredCsrfTokenResponder

`#[HttpExceptionResponder]` for `CsrfTokenMismatchException`. When `forms.csrf_expired.redirect` is on, it redirects the form back with the message flashed under `ERROR_KEY` (`'_token'`). Otherwise it returns `null`, so the `419` is rendered. Override the protected `message(): string` in a `#[Preference]` to change the text.

```php
use Marko\Forms\ExpiredCsrfTokenResponder;

public function respond(
    HttpExceptionInterface $exception,
    Request $request,
): ?Response;
```

### FlashedFormStateWriter

```php
use Marko\Forms\FlashedFormStateWriter;

public function flash(
    ValidationErrors $errors,
    array $input,
): void;
```

### SessionFlashedFormState

Implements `FlashedFormStateInterface` over `FlashDataInterface`. `marko/forms` binds it as the implementation.

```php
use Marko\Forms\SessionFlashedFormState;

public function errors(): ValidationErrors;
public function hasErrors(): bool;
public function old(
    string $key,
    mixed $default = null,
): mixed;
```

### FormTemplateFunctionProvider

`#[TemplateFunctions]` provider for `csrf_field()`, `csrf_token()`, `old()` and `errors()`.

```php
use Marko\Forms\View\FormTemplateFunctionProvider;

public function functions(): array;
public function csrfField(): string;
```

### FormViewDataProvider

`#[ViewData]` provider for `$errors` and `$old`.

```php
use Marko\Forms\View\FormViewDataProvider;

public function data(): array; // ['errors' => ValidationErrors, 'old' => OldInput]
```

### FormsConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `forms.*` keys, marked `#[ConfigSection('forms')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `array $neverFlash` | `forms.never_flash`, a list of dot paths |
| `string $fallbackRedirect` | `forms.fallback_redirect`, a local path |
| `bool $redirectsExpiredCsrfToken` | `forms.csrf_expired.redirect` |
| `string $expiredCsrfTokenMessage` | `forms.csrf_expired.message` |

A missing key or a value of the wrong type stops the boot. So does a blank or non-string `never_flash` entry, and a `fallback_redirect` that is not a local path. A blank message is refused only when it is shown, by `ExpiredCsrfTokenResponder`, which throws `FormsException`.

## Related Packages

- [`marko/routing`](/docs/packages/routing/) --- asks `ValidationErrorResponder` before rendering an HTTP exception
- [`marko/validation`](/docs/packages/validation/) --- throws `ValidationException` and defines `FlashedFormStateInterface`
- [`marko/session`](/docs/packages/session/) --- next-request flash data the form state is stored in
- [`marko/security`](/docs/packages/security/) --- CSRF tokens for `csrf_field()` and `csrf_token()`, and the `CsrfTokenMismatchException` that `ExpiredCsrfTokenResponder` answers
- [`marko/view`](/docs/packages/view/) --- template function and view data providers
- [`marko/inertia`](/docs/packages/inertia/) --- fills its `errors` prop from the flashed errors
- [`marko/testing`](/docs/packages/testing/) --- `assertSessionHasErrors()` and the other flashed form state assertions

# marko/forms

Server-rendered form round trips for Marko --- redirect back with flashed validation errors and old input (and, opt-in, for an expired CSRF token), plus `csrf_field()`, `old()` and `errors()` template helpers for Latte and Twig.

## Installation

```bash
composer require marko/forms
```

## Quick Example

```php
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;

#[Post('/register')]
public function store(Request $request): Response
{
    // On failure: 303 back to the form with the errors and old input flashed
    $this->validator->validateOrFail($request->post(), ['email' => ['required', 'email']]);

    // $this->redirector is an injected Marko\Routing\RedirectorInterface
    return $this->redirector->toRoute('welcome');
}
```

```latte
<form method="post">
    {csrf_field()}
    <input name="email" value={old('email')}>
    {if $errors->has('email')}<p>{$errors->first('email')}</p>{/if}
</form>
```

## Documentation

Full usage, API reference, and examples: [marko/forms](https://marko.build/docs/packages/forms/)

---
title: Validation
description: Validate input data with clear, composable rules.
---

Marko's validation system provides clear, composable rules for validating input data. Inject `ValidatorInterface` and define rules as simple arrays. `validateOrFail()` stops a request with invalid input, and `validate()` returns the errors for you to inspect.

## Setup

```bash
composer require marko/validation
```

## Basic Validation

In a controller, validate the request input with `validateOrFail()`:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;
use Marko\Validation\Contracts\ValidatorInterface;

readonly class PostController
{
    public function __construct(
        private ValidatorInterface $validator,
        private RedirectorInterface $redirector,
    ) {}

    #[Post('/posts')]
    public function store(Request $request): Response
    {
        $input = $request->input();

        $this->validator->validateOrFail($input, [
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string'],
            'email' => ['required', 'email'],
            'status' => ['in:draft,published'],
        ]);

        // The input is valid: save the post with $input['title'] and the rest

        return $this->redirector->toRoute('posts.index');
    }
}
```

When a rule fails, the action stops. The client gets a `422` with the errors of each field. With [`marko/forms`](/docs/packages/forms/) installed, a browser is sent back to the form instead, with the errors and the old input.

:::note[Validation or input attributes?]
[`#[FromBody]` and the other input attributes](/docs/guides/routing/#request-input) check that a value is there and has the right type, and answer `400` when it does not. That is enough for a flag or a page number. For a form that a person fills in, use the validator: it checks all fields, and its messages are written for that person.
:::

## Handling Validation Errors

To decide yourself what happens with the errors, use `validate()`. It returns a `ValidationErrors` object and never throws for invalid input:

```php
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Validation\ValidationErrors;

$errors = $this->validator->validate($data, $rules);

if ($errors->isNotEmpty()) {
    $errors->all();           // ['title' => ['The title field is required.']]
    $errors->has('title');    // true
    $errors->get('title');    // ['The title field is required.']
    $errors->first('title');  // 'The title field is required.'
}
```

Outside a controller, such as in a command, catch the exception that `validateOrFail()` throws:

```php
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Exceptions\ValidationException;

try {
    $this->validator->validateOrFail($data, $rules);
} catch (ValidationException $e) {
    $errors = $e->errors(); // ValidationErrors instance
}
```

## Custom Messages

Pass your own wording as the third argument. A message for one field is nested, field first, and a message at the top level applies to every field that has the rule. `:field` and the rule's own parameters, such as `:max`, are filled in:

```php
$errors = $this->validator->validate($data, [
    'title' => ['required', 'string', 'max:200'],
    'email' => ['required', 'email'],
], [
    'required' => 'Please fill in :field.',
    'title' => ['max' => 'Keep the title under :max characters.'],
]);

$errors->failedRules('title'); // e.g. ['max']
```

`failedRules()` returns the names of the rules that failed for a field. See [Custom Messages](/docs/packages/validation/#custom-messages) for placeholders, wildcard keys, custom rules and the mistakes that throw.

## Available Rules

| Rule | Description |
|---|---|
| `required` | Field must be present and not empty |
| `string` | Must be a string |
| `integer` | Must be an integer |
| `email` | Must be a valid email address |
| `min:n` | Minimum length (string) or value (number) |
| `max:n` | Maximum length (string) or value (number) |
| `in:a,b,c` | Must be one of the listed values |
| `url` | Must be a valid URL |
| `confirmed` | Must have a matching `_confirmation` field |

## Next Steps

- [Routing](/docs/guides/routing/) — validate request input in controllers
- [Error Handling](/docs/guides/error-handling/) — customize error responses
- [Validation package reference](/docs/packages/validation/) — full API details

# marko/authentication

Session and token-based authentication---guards protect routes, remember-me keeps users signed in, events track activity, middleware controls access.

## Installation

```bash
composer require marko/authentication
```

Session guards need a session driver (such as `marko/session-file`). Login throttling, which is on by default, needs a cache driver (such as `marko/cache-file`).

## Quick Example

```php title="app/web/src/Controller/LoginController.php"
<?php

declare(strict_types=1);

namespace App\Web\Controller;

use Marko\Authentication\AuthManager;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;
use SensitiveParameter;

class LoginController
{
    public function __construct(
        private AuthManager $authManager,
        private RedirectorInterface $redirector,
    ) {}

    #[Post('/login')]
    public function login(
        #[FromBody] string $email,
        #[FromBody] #[SensitiveParameter] string $password,
    ): Response {
        if ($this->authManager->attempt(['email' => $email, 'password' => $password])) {
            return $this->redirector->toRoute('dashboard');
        }

        return new Response('Invalid credentials', 401);
    }
}
```

## Documentation

Full usage, configuration, remember-me setup, events, and API reference: [marko/authentication](https://marko.build/docs/packages/authentication/)

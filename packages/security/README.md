# marko/security

CSRF protection and security headers middleware -- secure your routes with drop-in middleware. For CORS, use [marko/cors](https://marko.build/docs/packages/cors/).

## Installation

```bash
composer require marko/security
```

You also need a session driver (such as `marko/session-file`) and an encryption driver (such as `marko/encryption-openssl`, with `ENCRYPTION_KEY` set) for the CSRF token.

## Quick Example

`CsrfMiddleware` and `SecurityHeadersMiddleware` are registered globally, so every state-changing route is protected and every response carries security headers. Opt a route out explicitly:

```php
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\WithoutMiddleware;
use Marko\Routing\Http\Response;
use Marko\Security\Middleware\CsrfMiddleware;

class WebhookController
{
    #[Post('/webhooks/stripe')]
    #[WithoutMiddleware(CsrfMiddleware::class)]
    public function receive(): Response
    {
        return new Response('Received');
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/security](https://marko.build/docs/packages/security/)

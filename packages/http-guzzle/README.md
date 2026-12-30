# marko/http-guzzle

Guzzle-powered HTTP client driver--makes real HTTP requests using the battle-tested Guzzle library.

## Installation

```bash
composer require marko/http-guzzle
```

## Quick Example

```php title="app/web/src/Service/ApiClient.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Http\Contracts\HttpClientInterface;

class ApiClient
{
    public function __construct(
        private HttpClientInterface $httpClient,
    ) {}

    public function fetchData(): array
    {
        $response = $this->httpClient->get('https://api.example.com/data', [
            'headers' => ['Accept' => 'application/json'],
        ]);

        return $response->json();
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/http-guzzle](https://marko.build/docs/packages/http-guzzle/)

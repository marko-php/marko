---
title: marko/http-guzzle
description: Guzzle-powered HTTP client driver — makes real HTTP requests using the battle-tested Guzzle library.
---

Guzzle-powered HTTP client driver --- makes real HTTP requests using the battle-tested Guzzle library. Implements `HttpClientInterface` from [`marko/http`](/docs/packages/http/) using Guzzle under the hood. Connection failures throw `ConnectionException`; HTTP errors throw `HttpException` with the response attached.

## Installation

```bash
composer require marko/http-guzzle
```

This automatically installs `marko/http`.

## Configuration

Every request gets a timeout by default, so a slow or unresponsive upstream can't tie up a PHP worker indefinitely. The defaults live in `config/http-guzzle.php`:

```php title="config/http-guzzle.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'timeout' => Env::float('GUZZLE_TIMEOUT', 30.0, Range::atLeast(0.0)),
    'connect_timeout' => Env::float('GUZZLE_CONNECT_TIMEOUT', 10.0, Range::atLeast(0.0)),
];
```

| Key | Env var | Default | Description |
|---|---|---|---|
| `timeout` | `GUZZLE_TIMEOUT` | `30.0` | Seconds to wait for the whole request. `0` waits forever. |
| `connect_timeout` | `GUZZLE_CONNECT_TIMEOUT` | `10.0` | Seconds to wait while connecting. `0` waits forever. |

A `timeout` or `connect_timeout` passed on an individual request (or in the `guzzle` escape hatch) overrides the configured value for that request. A negative configured value throws `ConfigException` on the first request.

### Upgrading: renamed variables

`HTTP_GUZZLE_TIMEOUT` is now `GUZZLE_TIMEOUT` and `HTTP_GUZZLE_CONNECT_TIMEOUT` is now `GUZZLE_CONNECT_TIMEOUT`. Config variable names must not start with `HTTP_`, because a request header such as `Guzzle-Timeout: 0` is exposed to PHP as `HTTP_GUZZLE_TIMEOUT` under CGI, PHP-FPM and mod_php and could remove the outbound timeout. Rename the variables in your `.env` and server environment. The old names are no longer read, so the defaults apply until you do. If you use the discovery cache, run `marko discovery:cache` again, because a cache built with the old variables still holds their values.

## Usage

### Automatic via Binding

Installing the package binds `HttpClientInterface` to `GuzzleHttpClient`, so there is nothing to add to your `module.php`. Inject `HttpClientInterface` anywhere:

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
            'timeout' => 10,
            'headers' => ['Accept' => 'application/json'],
        ]);

        return $response->json();
    }
}
```

### Handling Errors

```php
use Marko\Http\Exceptions\ConnectionException;
use Marko\Http\Exceptions\HttpException;

try {
    $response = $this->httpClient->get('https://api.example.com/resource');
} catch (ConnectionException $e) {
    // No response: DNS, refused connection, timeout, etc.
} catch (HttpException $e) {
    // HTTP error (4xx, 5xx) --- response may be available
    $errorResponse = $e->getResponse();
}
```

The driver maps Guzzle failures as follows:

| Failure | Thrown |
|---|---|
| Network failure with no response, including a timeout | `ConnectionException` |
| A timeout that fires after the response headers arrived | `ConnectionException`, with no response attached |
| A 4xx/5xx response (unless `http_errors` is `false`) | `HttpException`, with the response attached |
| Any other Guzzle transfer failure | `HttpException`, without a response |
| An option value Guzzle rejects, such as a non-string header value | `InvalidRequestOptionException` |

The request method is upper-cased before it is sent, so `request('patch', ...)` goes out as `PATCH`.

Pass `'http_errors' => false` to receive 4xx/5xx responses as a normal `HttpResponse` instead of an exception. See [Error Responses](/docs/packages/http/#error-responses).

Exception messages are safe to log: any URL in the message has its query string replaced with `?…` and its userinfo replaced with `***@`, so an API key in `?api_key=...` or credentials in `https://user:pass@host` don't end up in your logs. The original Guzzle exception, which still holds the full URL, is available via `$e->getPrevious()`.

### Request Options and Validation

`GuzzleHttpClient` accepts the portable option set documented in [`marko/http`](/docs/packages/http/#request-options) and validates it with `RequestOptions::validate()` before sending. An unknown key, conflicting body options, or a malformed value throws `InvalidRequestOptionException` --- nothing is silently dropped.

Portable options map to Guzzle as follows:

| Option | Sent to Guzzle as |
|---|---|
| `headers`, `body`, `json`, `form_params`, `multipart`, `query`, `timeout`, `connect_timeout`, `verify`, `proxy` | The Guzzle option of the same name. Dates in `json` become [RFC 3339 strings](/docs/packages/routing/#dates-in-json) first |
| `auth` `['user', 'pass']` | Guzzle `auth` (HTTP basic) |
| `auth` `['bearer' => $token]` | An `Authorization: Bearer $token` header |
| `allow_redirects` `true`/`false` | Guzzle `allow_redirects` |
| `allow_redirects` `int` | Guzzle `allow_redirects` with `['max' => $int]` |
| `http_errors` | Guzzle `http_errors` (default `true`) |
| `resolve_to` | Guzzle `curl` options `CURLOPT_RESOLVE` (`host:port:address`) and `CURLOPT_FRESH_CONNECT` |
| `max_response_bytes` | A size-limited sink plus a `Content-Length` check: the transfer is aborted with `ResponseTooLargeException` once the body exceeds the limit, and a declared `Content-Length` above it is rejected before the body is read. The buffer is closed after every request |
| `decode_content` | Guzzle `decode_content` |

With `max_response_bytes` set, the `guzzle` escape hatch may not set `sink`, `on_headers`, `stream` or `decode_content` (use the portable `decode_content` option), or the cURL write and header functions (`CURLOPT_WRITEFUNCTION`, `CURLOPT_HEADERFUNCTION`). Each would bypass the limit, so the request throws `InvalidRequestOptionException` before anything is sent.

### Pinning to an IP

`resolve_to` (see [Pinning the Connection to an IP](/docs/packages/http/#pinning-the-connection-to-an-ip)) is implemented with cURL's `CURLOPT_RESOLVE`, which maps the URL's host and port (`443`/`80` by default) to the given address, so the `Host` header, SNI and certificate checks keep the hostname. A host that is not a plain DNS name or an IP literal throws `InvalidRequestOptionException` instead of being sent with a pin cURL may ignore. `CURLOPT_FRESH_CONNECT` makes cURL open a new connection rather than reuse a pooled one opened to an earlier DNS answer.

Only Guzzle's cURL handlers can pin a connection, so the request throws `InvalidRequestOptionException` before anything is sent when:

- the PHP `curl` extension is not loaded (Guzzle would fall back to its stream handler),
- the `guzzle` escape hatch sets `stream`, `proxy`, a non-`false` `allow_redirects`, or `curl` options `CURLOPT_RESOLVE` / `CURLOPT_CONNECT_TO`,
- the URL is not an absolute `http`/`https` URL, or its host is an IP literal other than the pinned address.

Other `curl` options in the escape hatch are kept alongside the pin, except cURL proxy options, which are rejected together with `resolve_to`. A pinned request ignores proxy environment variables (`HTTP_PROXY`, `HTTPS_PROXY`, `ALL_PROXY`, ...), because a proxy would resolve the hostname itself and defeat the pin.

### The `guzzle` Escape Hatch

For a Guzzle feature outside the portable set (`cert`, `ssl_key`, `sink`, `on_stats`, `debug`, ...), pass a `guzzle` array. It is merged verbatim over the options above, so it wins on conflict (except for the pinning options above, which are rejected rather than overridden):

```php
$response = $this->httpClient->get('https://internal.example.com/report.csv', [
    'timeout' => 30,
    'guzzle' => [
        'cert' => '/etc/ssl/client.pem',
        'sink' => '/tmp/report.csv',
    ],
]);
```

The `guzzle` key is **not portable**: any other `HttpClientInterface` driver, and `FakeHttpClient`, reject it with `InvalidRequestOptionException`. Keeping it at the call site makes the reach past the interface explicit. The constant `GuzzleHttpClient::GUZZLE_OPTIONS` holds the key name.

### Response Headers

Guzzle exposes each response header as a list of values, and the driver passes that list through unchanged. `HttpResponse::headers()` returns one string per header, with repeated values joined by `", "`, which is lossy for `Set-Cookie` (its `Expires` attribute contains a comma). Read each cookie with [`headerValues()`](/docs/packages/http/#reading-response-headers):

```php
$response = $client->get('https://sso.example.com/handoff');

foreach ($response->headerValues('set-cookie') as $cookie) {
    // one complete Set-Cookie value per iteration
}
```

## Customization

Extend `GuzzleHttpClient` via Preference to customize the underlying Guzzle client:

```php title="app/web/src/Http/CustomGuzzleClient.php"
<?php

declare(strict_types=1);

namespace App\Web\Http;

use Marko\Core\Attributes\Preference;
use Marko\Http\Guzzle\GuzzleHttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;

#[Preference(replaces: GuzzleHttpClient::class)]
class CustomGuzzleClient extends GuzzleHttpClient
{
    protected function createClient(): GuzzleClientInterface
    {
        return new Client([
            'base_uri' => 'https://api.example.com',
            'headers' => ['User-Agent' => 'my-app/1.0'],
        ]);
    }
}
```

The `createClient()` method is called lazily on first request --- override it to set base URIs, middleware, or any other Guzzle configuration. Timeouts set on the Guzzle client here are overridden by the per-request defaults from `config/http-guzzle.php`; change the timeouts there instead.

## API Reference

### GuzzleHttpClient

Implements `HttpClientInterface`. See [`marko/http`](/docs/packages/http/) for the full contract.

| Method | Description |
|---|---|
| `__construct(ConfigRepositoryInterface $config)` | Reads the default timeouts from `http-guzzle.*` config; autowired by the container |
| `request(string $method, string $url, array $options = []): HttpResponse` | Send a request with any HTTP method |
| `get(string $url, array $options = []): HttpResponse` | Send a GET request |
| `post(string $url, array $options = []): HttpResponse` | Send a POST request |
| `put(string $url, array $options = []): HttpResponse` | Send a PUT request |
| `patch(string $url, array $options = []): HttpResponse` | Send a PATCH request |
| `delete(string $url, array $options = []): HttpResponse` | Send a DELETE request |
| `createClient(): GuzzleClientInterface` | Protected --- override via Preference to customize the Guzzle client |

All methods throw `InvalidRequestOptionException` for invalid options, `ConnectionException` on network failures and timeouts, and `HttpException` on HTTP error responses (4xx, 5xx) unless `http_errors` is `false`. The `HttpException` carries the `HttpResponse` when Guzzle has one; see [Handling Errors](#handling-errors). Exception messages have URL query strings and userinfo redacted.

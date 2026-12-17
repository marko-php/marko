---
title: Testing
description: Test your Marko application with Pest PHP and built-in fakes.
---

Marko uses [Pest PHP](https://pestphp.com/) for testing and provides a `marko/testing` package with fakes for all major services.

## Setup

Apps created from [`marko/skeleton`](/docs/packages/skeleton/) already have both packages. Otherwise, install them:

```bash
composer require --dev marko/testing pestphp/pest
```

Apps created from `marko/skeleton` already ship `tests/Pest.php`. For any other app, create it. `Marko\Testing\TestCase` registers the autoloaders of your `app/` and `modules/` modules, so tests can use their classes:

```php title="tests/Pest.php"
<?php

declare(strict_types=1);

use Marko\Testing\TestCase;

uses(TestCase::class)->in(__DIR__);
```

## Running Tests

```bash
# Run all tests
./vendor/bin/pest --parallel

# Run with coverage
./vendor/bin/pest --parallel --coverage --min=80

# Run a specific test file
./vendor/bin/pest tests/Feature/PostTest.php
```

## Writing Tests

Pest tests are expressive and concise:

```php title="tests/Feature/PostTest.php"
<?php

declare(strict_types=1);

use App\Blog\Events\Post\PostCreated;
use App\Blog\Services\PostService;
use Marko\Testing\Fake\FakeEventDispatcher;

test('creates a post and dispatches event', function () {
    $events = new FakeEventDispatcher();
    $service = new PostService(eventDispatcher: $events);

    $post = $service->createPost('Hello', 'World');

    expect($post->title)->toBe('Hello')
        ->and($post->body)->toBe('World');

    $events->assertDispatched(PostCreated::class);
});
```

## Available Fakes

The `marko/testing` package provides test doubles for common interfaces, including these. The [package reference](/docs/packages/testing/) lists the rest, such as the HTTP client, filesystem, clock and notification sender:

| Fake | Replaces |
|---|---|
| `FakeEventDispatcher` | `EventDispatcherInterface` |
| `FakeMailer` | `MailerInterface` |
| `FakeQueue` | `QueueInterface` |
| `FakeSession` | `SessionInterface` |
| `FakeCookieJar` | `CookieJarInterface` |
| `FakeLogger` | `LoggerInterface` |
| `FakeConfigRepository` | `ConfigRepositoryInterface` |
| `FakeAuthenticatable` | `AuthenticatableInterface` |
| `FakeUserProvider` | `UserProviderInterface` |
| `FakeProcessRunner` | `ProcessRunnerInterface` |
| `FakeUuidGenerator` | `UuidGeneratorInterface` |

Fakes that record calls, such as the event dispatcher, mailer, queue and logger, have `assertXxx()` methods for verifying behavior:

```php
$mailer = new FakeMailer();

// ... code that sends mail

$mailer->assertSent();
$mailer->assertSentCount(1);
```

## Custom Pest Expectations

Marko auto-loads custom expectations for cleaner assertions:

```php
// Instead of: $events->assertDispatched(PostCreated::class)
expect($events)->toHaveDispatched(PostCreated::class);

// Instead of: $mailer->assertSent()
expect($mailer)->toHaveSent();

// Instead of: $queue->assertPushed(SendEmail::class)
expect($queue)->toHavePushed(SendEmail::class);

// Instead of: $logger->assertLogged(...)
expect($logger)->toHaveLogged('User logged in');
```

## Testing with FakeConfigRepository

Pass a flat dot-notation array:

```php
$config = new FakeConfigRepository([
    'authentication.default.guard' => 'web',
    'authentication.guards.web.driver' => 'session',
]);

$service = new AuthService(config: $config);
```

## Test Naming Conventions

Marko tests use present tense, concise names:

```php
// Good
test('creates a post with valid data', function () { /* ... */ });
test('throws when title is empty', function () { /* ... */ });

// Avoid
test('it should be able to demonstrate creating a post', function () { /* ... */ });
```

## Next Steps

- [Error Handling](/docs/guides/error-handling/) — test error scenarios
- [Authentication](/docs/guides/authentication/) — test auth flows with fakes
- [Testing package reference](/docs/packages/testing/) — full API details

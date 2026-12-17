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

Apps created from `marko/skeleton` already ship `tests/Pest.php`. For any other app, create it. Classes of your `app/` and `modules/` modules load in tests with nothing to set up: `marko/testing` registers their autoloaders when Pest boots, and `Marko\Testing\TestCase` does the same before each test. If `tests/Pest.php` itself uses your classes, see [Module Autoloading](/docs/packages/testing/#module-autoloading). A minimal file:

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

## HTTP Tests

Test a controller through its route. `TestClient` sends the request through your real router, middleware and controller, without a web server. Create one client for each test:

```php title="tests/Pest.php"
use Marko\Testing\Http\TestClient;

uses()->beforeEach(function () {
    $this->http = TestClient::boot(dirname(__DIR__));
})->in('Feature');
```

```php title="tests/Feature/DashboardTest.php"
use Marko\Testing\Fake\FakeAuthenticatable;

it('sends a guest to the login page', function () {
    $this->http->get('/dashboard')->assertRedirect('/login');
});

it('shows the dashboard to a logged-in user', function () {
    $this->http->actingAs(new FakeAuthenticatable(id: 7))
        ->get('/dashboard')
        ->assertOk()
        ->assertSee('Welcome');
});
```

`actingAs()` logs a user in for the rest of the test, without a login form. Pass your own user entity when the page needs more than an id, for example when the action has a `#[CurrentUser] User $user` parameter.

With [marko/security](/docs/packages/security/) installed, a POST needs a CSRF token, as it does in a browser. Request a page with a form first, then call `withCsrfToken()`:

```php title="tests/Feature/ContactTest.php"
it('sends the contact form', function () {
    $this->http->get('/contact');

    $this->http->withCsrfToken()
        ->post('/contact', ['message' => 'Hello'])
        ->assertRedirect('/contact/thanks')
        ->assertSessionHasFlash('success');
});
```

For a JSON API, use `getJson()`, `postJson()` and `assertJsonPath()`. See [HTTP Tests](/docs/packages/testing/#http-tests) for every request method and assertion.

## Database Tests

Tests that use the database need `marko/database` and a driver. One line in `tests/Pest.php` boots your application once, migrates it, and wraps each test in a transaction that is rolled back afterwards:

```php title="tests/Pest.php"
use Marko\Testing\Database\RefreshDatabase;

RefreshDatabase::perTest(dirname(__DIR__))->in('Feature');
```

Each test then has `$this->database`. `$this->database->client()` is a `TestClient` inside the test's transaction, so you do not need the `$this->http` client from above. `swap()` replaces a service for that test only:

```php title="tests/Feature/WelcomeMailTest.php"
use Marko\Mail\Contracts\MailerInterface;
use Marko\Testing\Fake\FakeMailer;

it('sends a welcome mail', function () {
    $mailer = new FakeMailer();
    $this->database->swap(MailerInterface::class, $mailer);

    $http = $this->database->client();
    $http->get('/register');

    $http->withCsrfToken()->post('/register', ['email' => 'a@b.c'])->assertRedirect('/welcome');

    $mailer->assertSent();
});
```

With `pest --parallel`, each worker uses its own database, named `<database>_test_<token>`. It is created and migrated for you when it is missing. The test run must use `APP_ENV=testing` (apps from `marko/skeleton` already set it in `phpunit.xml`), and the database user needs the right to create databases. See [Database Tests](/docs/packages/testing/#database-tests) in the package reference for the details and limits.

### Test Data

Build the rows a test needs with an `EntityFactory`. The factory holds the values that make an entity valid, so each test names only what it is about:

```php title="tests/Factory/PostFactory.php"
<?php

declare(strict_types=1);

namespace Tests\Factory;

use App\Blog\Entity\Post;
use App\Blog\Repository\PostRepository;
use Marko\Database\Testing\EntityFactory;

/**
 * @extends EntityFactory<Post>
 */
class PostFactory extends EntityFactory
{
    protected const string REPOSITORY = PostRepository::class;

    protected function definition(): Post
    {
        $post = new Post();
        $post->title = 'A post';
        $post->body = 'Some text';

        return $post;
    }
}
```

```php title="tests/Feature/PostListTest.php"
use App\Blog\Entity\Post;
use Tests\Factory\PostFactory;

it('lists only published posts', function () {
    $posts = new PostFactory($this->database->application()->container);
    $posts->create(fn (Post $post) => $post->title = 'A draft');
    $posts->create(function (Post $post): void {
        $post->title = 'A live post';
        $post->published = true;
    });

    $this->database->client()->get('/posts')
        ->assertSee('A live post')
        ->assertDontSee('A draft');
});
```

Composer must know the `Tests\` namespace. Add it to your project's `composer.json`, then run `composer dump-autoload`:

```json title="composer.json"
{
    "autoload-dev": {
        "psr-4": {
            "Tests\\": "tests/"
        }
    }
}
```

`make()` builds an entity without saving it, and `createMany()` saves several. See [Entity Factories](/docs/packages/database/#entity-factories).

## Console Command Tests

`TestConsole` runs a command through your application and returns its exit code and output. `$this->database->console()` shares the test transaction:

```php title="tests/Feature/QueueWorkTest.php"
it('processes one job', function () {
    $this->database->console()
        ->run('queue:work', ['--once'])
        ->assertSuccessful()
        ->assertOutputContains('Processing jobs from queue...');
});
```

See [Console Commands](/docs/packages/testing/#console-commands) for questions, failures and exceptions.

## View Tests

To test a template, render it to a string:

```php title="tests/Feature/PostTemplateTest.php"
use Marko\View\ViewInterface;

it('renders the post title', function () {
    $view = $this->database->application()->container->get(ViewInterface::class);

    expect($view->renderToString('blog::post/show', ['title' => 'Hello world']))->toContain('Hello world');
});
```

See [Views](/docs/packages/testing/#views).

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
| `FakeCache` | `CacheInterface` |
| `FakeLockFactory` | `LockFactoryInterface` |
| `FakeRateLimiter` | `RateLimiterInterface` |
| `FakeSleeper` | `SleeperInterface` |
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

A [typed config object](/docs/packages/config/#typed-config-objects) needs no fake. Build it with the values the test is about:

```php
use App\Blog\Config\BlogConfig;

$blogConfig = new BlogConfig(siteName: 'My Blog', postsPerPage: 5);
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
- [Authentication](/docs/guides/authentication/) — guards, users and middleware
- [Testing package reference](/docs/packages/testing/) — full API details

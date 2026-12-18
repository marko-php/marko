<?php

declare(strict_types=1);

use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Inertia;
use Marko\Inertia\Ssr\SsrClient;
use Marko\Inertia\Ssr\SsrTransportInterface;
use Marko\Inertia\Tests\FlashedErrors;
use Marko\Routing\Http\Request;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;
use Marko\Validation\Contracts\FlashedFormStateInterface;
use Marko\Vite\Vite;

beforeEach(function () {
    $this->basePath = dirname(__DIR__);
    $this->paths = new ProjectPaths($this->basePath);
});

function createInertia(
    array $config = [],
    array $viteConfig = [],
    ?FlashedFormStateInterface $formState = null,
    ?SsrTransportInterface $ssrTransport = null,
): Inertia {
    $mergedConfig = new FakeConfigRepository(array_merge([
        'inertia.version' => '1.0',
        'inertia.asset_entry' => null,
        'inertia.ssr.enabled' => false,
        'inertia.ssr.url' => 'http://localhost:13714',
        'vite.entry' => 'app/web/resources/js/app.js',
        'vite.build_directory' => 'build',
        'vite.manifest_filename' => '.vite/manifest.json',
        'vite.dev_server_url' => 'http://localhost:5173',
        'vite.dev_server_stylesheets' => [],
        'vite.use_dev_server' => true,
    ], $config, array_combine(
        array_map(static fn (string $key): string => "vite.$key", array_keys($viteConfig)),
        array_values($viteConfig),
    ) ?: []));

    $paths = new ProjectPaths(dirname(__DIR__));
    $vite = new Vite($mergedConfig, $paths);
    $ssrClient = new SsrClient($mergedConfig, $ssrTransport ?? new NullSsrTransport());

    return new Inertia($mergedConfig, $vite, $ssrClient, new FakeSession(), $formState);
}

test('inertia returns json for inertia requests', function () {
    $inertia = createInertia();
    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);

    $response = $inertia->render($request, 'Dashboard', ['user' => ['name' => 'Test']]);

    expect($response->statusCode())->toBe(200)
        ->and($response->headers()['Content-Type'])->toBe('application/json')
        ->and($response->headers()['Vary'])->toBe('X-Inertia');

    $data = json_decode($response->body(), true);
    expect($data['component'])->toBe('Dashboard')
        ->and($data['props'])->toHaveKey('errors')
        ->and($data['props']['user']['name'])->toBe('Test');
});

test('inertia returns html for non-inertia requests', function () {
    $inertia = createInertia();
    $request = new Request();

    $response = $inertia->render($request, 'Dashboard', ['user' => ['name' => 'Test']]);

    expect($response->statusCode())->toBe(200)
        ->and($response->headers()['Content-Type'])->toBe('text/html; charset=utf-8')
        ->and($response->headers()['Vary'])->toBe('X-Inertia')
        ->and($response->body())->toContain('<!DOCTYPE html>')
        ->toContain('<script data-page="app" type="application/json">')
        ->toContain('data-page=');
});

test('inertia html can target a custom vite asset entry', function () {
    $inertia = createInertia(viteConfig: [
        'dev_server_url' => 'http://localhost:5173',
        'dev_server_stylesheets' => [],
        'use_dev_server' => true,
    ]);
    $request = new Request();

    $response = $inertia->render(
        request: $request,
        component: 'ReactHome',
        assetEntry: 'app/react-web/resources/js/app.jsx',
    );

    expect($response->body())->toContain('http://localhost:5173/app/react-web/resources/js/app.jsx')
        ->not->toContain('app/web/resources/js/app.js');
});

test('inertia html defaults to the configured vite entry', function () {
    $inertia = createInertia(viteConfig: [
        'entry' => 'app/admin/resources/js/admin.js',
        'dev_server_url' => 'http://localhost:5173',
        'dev_server_stylesheets' => [],
        'use_dev_server' => true,
    ]);
    $request = new Request();

    $response = $inertia->render($request, 'AdminHome');

    expect($response->body())->toContain('http://localhost:5173/app/admin/resources/js/admin.js')
        ->not->toContain('app/web/resources/js/app.js');
});

test('inertia html defaults to the configured inertia asset entry when present', function () {
    $inertia = createInertia([
        'inertia.asset_entry' => 'app/react-web/resources/js/app.jsx',
    ], [
        'entry' => 'app/web/resources/js/app.js',
        'dev_server_url' => 'http://localhost:5173',
        'dev_server_stylesheets' => [],
        'use_dev_server' => true,
    ]);
    $request = new Request();

    $response = $inertia->render($request, 'ReactHome');

    expect($response->body())->toContain('http://localhost:5173/app/react-web/resources/js/app.jsx')
        ->not->toContain('app/web/resources/js/app.js');
});

test('it ignores a key it does not know', function () {
    $inertia = createInertia(['inertia.somethingElse' => 'value']);

    expect($inertia->render(new Request(), 'Home')->body())->toContain('<!DOCTYPE html>');
});

test('inertia merges shared data with page props', function () {
    $inertia = createInertia();
    $inertia->share('flash', ['message' => 'Hello']);

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);
    $response = $inertia->render($request, 'Dashboard', ['user' => ['name' => 'Test']]);

    $data = json_decode($response->body(), true);
    expect($data['props']['flash']['message'])->toBe('Hello')
        ->and($data['props']['user']['name'])->toBe('Test');
});

test('it implements the resettable contract', function () {
    $inertia = createInertia();

    expect($inertia)->toBeInstanceOf(ResettableInterface::class);
});

test('it clears shared props when reset', function () {
    $inertia = createInertia();
    $inertia->share('user', ['name' => 'Alice']);

    $inertia->reset();

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);
    $response = $inertia->render($request, 'Dashboard');

    $data = json_decode($response->body(), true);
    expect($data['props'])->not->toHaveKey('user');
});

test('it does not carry shared props into a later render after reset', function () {
    $inertia = createInertia();
    $inertia->share('user', ['name' => 'Alice']);

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);
    $firstResponse = $inertia->render($request, 'Dashboard');
    $firstData = json_decode($firstResponse->body(), true);

    $inertia->reset();

    $secondResponse = $inertia->render($request, 'Dashboard');
    $secondData = json_decode($secondResponse->body(), true);

    expect($firstData['props']['user']['name'])->toBe('Alice')
        ->and($secondData['props'])->not->toHaveKey('user');
});

test('it leaves shared props intact when not reset', function () {
    $inertia = createInertia();
    $inertia->share('user', ['name' => 'Alice']);

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);
    $response = $inertia->render($request, 'Dashboard');

    $data = json_decode($response->body(), true);
    expect($data['props']['user']['name'])->toBe('Alice');
});

test('inertia location redirect returns x-inertia-location header', function () {
    $inertia = createInertia();
    $response = $inertia->location('https://example.com');

    expect($response->statusCode())->toBe(409)
        ->and($response->headers()['Vary'])->toBe('X-Inertia')
        ->and($response->headers()['X-Inertia-Location'])->toBe('https://example.com');
});

test('inertia resolves lazy props on full load', function () {
    $inertia = createInertia();
    $called = false;

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);
    $response = $inertia->render($request, 'Dashboard', [
        'user' => ['name' => 'Test'],
        'expensive' => function () use (&$called) {
            $called = true;

            return ['data' => 'loaded'];
        },
    ]);

    expect($called)->toBeTrue();

    $data = json_decode($response->body(), true);
    expect($data['props']['expensive']['data'])->toBe('loaded');
});

it('writes dates in props as RFC 3339 strings in an Inertia response', function (): void {
    $inertia = createInertia();
    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);

    $response = $inertia->render($request, 'Posts', [
        'publishedAt' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('-05:00')),
        'lazy' => fn (): array => ['at' => new DateTimeImmutable('2026-12-19 10:00:00', new DateTimeZone('+01:00'))],
    ]);

    $data = json_decode($response->body(), true);

    expect($data['props']['publishedAt'])->toBe('2026-12-18T09:30:00-05:00')
        ->and($data['props']['lazy']['at'])->toBe('2026-12-19T10:00:00+01:00');
});

it('writes dates in props as RFC 3339 strings in the root view', function (): void {
    $inertia = createInertia();

    $response = $inertia->render(new Request(), 'Posts', [
        'publishedAt' => new DateTimeImmutable('2026-12-18 09:30:00', new DateTimeZone('-05:00')),
    ]);

    expect($response->body())->toContain('"publishedAt":"2026-12-18T09:30:00-05:00"')
        ->not->toContain('timezone_type');
});

test('inertia skips lazy props on partial reload when not requested', function () {
    $inertia = createInertia();
    $called = false;

    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Dashboard',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'user',
    ]);

    $response = $inertia->render($request, 'Dashboard', [
        'user' => ['name' => 'Test'],
        'expensive' => function () use (&$called) {
            $called = true;

            return ['data' => 'loaded'];
        },
    ]);

    expect($called)->toBeFalse();

    $data = json_decode($response->body(), true);
    expect($data['props']['user']['name'])->toBe('Test')
        ->and($data['props'])->not->toHaveKey('expensive');
});

test('inertia applies partial except headers with precedence over partial data', function () {
    $inertia = createInertia();
    $called = false;

    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Dashboard',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'user',
        'HTTP_X_INERTIA_PARTIAL_EXCEPT' => 'stats',
    ]);

    $response = $inertia->render($request, 'Dashboard', [
        'user' => ['name' => 'Test'],
        'stats' => fn () => ['visits' => 100],
        'notifications' => function () use (&$called) {
            $called = true;

            return ['count' => 2];
        },
    ]);

    expect($called)->toBeTrue();

    $data = json_decode($response->body(), true);
    expect($data['props'])->toHaveKey('user')
        ->toHaveKey('notifications')
        ->not->toHaveKey('stats');
});

test('inertia fills the errors prop from flashed validation errors', function () {
    $inertia = createInertia(formState: new FlashedErrors([
        'email' => ['The email field is required.'],
        'name' => ['Too short.', 'Not a name.'],
    ]));

    $response = $inertia->render(new Request(server: ['HTTP_X_INERTIA' => 'true']), 'Register');

    expect(json_decode($response->body(), true)['props']['errors'])->toBe([
        'email' => ['The email field is required.'],
        'name' => ['Too short.', 'Not a name.'],
    ]);
});

test('inertia keeps flashed errors during partial reloads', function () {
    $inertia = createInertia(formState: new FlashedErrors(['email' => ['Required.']]));
    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Register',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'form',
    ]);

    $response = $inertia->render($request, 'Register', ['form' => [], 'other' => 1]);

    expect(json_decode($response->body(), true)['props']['errors'])->toBe(['email' => ['Required.']]);
});

test('inertia shares an empty errors object when nothing was flashed', function () {
    $response = createInertia(formState: new FlashedErrors())
        ->render(new Request(server: ['HTTP_X_INERTIA' => 'true']), 'Register');

    expect($response->body())->toContain('"errors":{}');
});

test('inertia shares an empty errors object without a flashed form state reader', function () {
    $response = createInertia()->render(new Request(server: ['HTTP_X_INERTIA' => 'true']), 'Register');

    expect($response->body())->toContain('"errors":{}');
});

test('inertia keeps errors available during partial reloads', function () {
    $inertia = createInertia();

    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Login',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'form',
    ]);

    $response = $inertia->render($request, 'Login', [
        'form' => ['email' => 'demo@example.com'],
        'errors' => ['email' => 'Invalid email'],
        'expensive' => fn () => ['skipped' => false],
    ]);

    $data = json_decode($response->body(), true);
    expect($data['props'])->toHaveKey('form')
        ->and($data['props']['errors']['email'])->toBe('Invalid email')
        ->and($data['props'])->not->toHaveKey('expensive');
});

test('inertia includes flash in partial reloads', function () {
    $inertia = createInertia();
    $inertia->flash('success', 'Saved!');

    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Dashboard',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'user',
    ]);

    $response = $inertia->render($request, 'Dashboard', [
        'user' => ['name' => 'Test'],
    ]);

    $data = json_decode($response->body(), true);
    expect($data['props']['flash']['success'])->toBe(['Saved!'])
        ->and($data['props']['user']['name'])->toBe('Test');
});

test('inertia clears flash after it is rendered once', function () {
    $inertia = createInertia();
    $inertia->flash('success', 'Saved!');

    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);

    $first = json_decode($inertia->render($request, 'Dashboard')->body(), true);
    $second = json_decode($inertia->render($request, 'Dashboard')->body(), true);

    expect($first['props']['flash']['success'])->toBe(['Saved!'])
        ->and($second['props']['flash'])->toBeEmpty();
});

test('inertia html response escapes embedded page json safely', function () {
    $inertia = createInertia();
    $request = new Request();

    $response = $inertia->render($request, 'Dashboard', [
        'payload' => '</script><script>alert("xss")</script>',
    ]);

    expect($response->body())->not->toContain('</script><script>alert')
        ->toContain('\\u003C\\/script\\u003E');
});

test('inertia throws a loud exception for invalid version config', function () {
    $inertia = createInertia(['inertia.version' => ['invalid']]);

    expect(fn () => $inertia->version())
        ->toThrow(
            InertiaConfigurationException::class,
            'Inertia configuration key "inertia.version" must be a string, number, or null.',
        );
});

it('includes the query string in the Inertia page url', function (): void {
    $inertia = createInertia();
    $request = new Request(
        server: ['HTTP_X_INERTIA' => 'true', 'REQUEST_URI' => '/users?page=2'],
    );

    $response = $inertia->render($request, 'Users');
    $data = json_decode($response->body(), true);

    expect($data['url'])->toBe('/users?page=2');
});

it('reports only the path when the request has no query string', function (): void {
    $inertia = createInertia();
    $request = new Request(
        server: ['HTTP_X_INERTIA' => 'true', 'REQUEST_URI' => '/users'],
    );

    $response = $inertia->render($request, 'Users');
    $data = json_decode($response->body(), true);

    expect($data['url'])->toBe('/users');
});

it(
    'preserves a literal plus or percent-encoded space in the query string unchanged in the page url',
    function (): void {
        $inertia = createInertia();

        $requestPlus = new Request(
            server: ['HTTP_X_INERTIA' => 'true', 'REQUEST_URI' => '/search?q=hello+world'],
        );
        $requestEncoded = new Request(
            server: ['HTTP_X_INERTIA' => 'true', 'REQUEST_URI' => '/search?q=hello%20world'],
        );

        $dataPlus = json_decode($inertia->render($requestPlus, 'Search')->body(), true);
        $dataEncoded = json_decode($inertia->render($requestEncoded, 'Search')->body(), true);

        expect($dataPlus['url'])->toBe('/search?q=hello+world')
            ->and($dataEncoded['url'])->toBe('/search?q=hello%20world');
    },
);

it(
    'resolves a closure prop and a shared closure before encoding the root view and the SSR request',
    function (): void {
        $props = ['posts' => fn (): array => ['first' => 'Hello']];
        $transport = new RecordingInertiaSsrTransport();
        $withSsr = createInertia(config: ['inertia.ssr.enabled' => true], ssrTransport: $transport);
        $withSsr->share('auth', fn (): array => ['name' => 'Ada']);
        $withoutSsr = createInertia();
        $withoutSsr->share('auth', fn (): array => ['name' => 'Ada']);

        $withSsr->render(new Request(), 'Posts', $props);
        $rootView = $withoutSsr->render(new Request(), 'Posts', $props)->body();
        $sent = json_decode($transport->body, true);

        expect($rootView)->toContain('"posts":{"first":"Hello"}')
            ->toContain('"auth":{"name":"Ada"}')
            ->and($sent['props']['posts'])->toBe(['first' => 'Hello'])
            ->and($sent['props']['auth'])->toBe(['name' => 'Ada']);
    },
);

it('resolves a closure prop that a partial reload asks for', function (): void {
    $inertia = createInertia();
    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Posts',
        'HTTP_X_INERTIA_PARTIAL_DATA' => 'posts',
    ]);

    $response = $inertia->render($request, 'Posts', [
        'posts' => fn (): array => ['first' => 'Hello'],
        'other' => fn (): array => ['second' => 'World'],
    ]);

    $props = json_decode($response->body(), true)['props'];

    expect($props['posts'])->toBe(['first' => 'Hello'])
        ->and($props)->not->toHaveKey('other');
});

it('does not call a closure prop that a partial reload excludes', function (): void {
    $inertia = createInertia();
    $calls = [];
    $request = new Request(server: [
        'HTTP_X_INERTIA' => 'true',
        'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Posts',
        'HTTP_X_INERTIA_PARTIAL_EXCEPT' => 'expensive',
    ]);

    $response = $inertia->render($request, 'Posts', [
        'posts' => function () use (&$calls): array {
            $calls[] = 'posts';

            return ['first' => 'Hello'];
        },
        'expensive' => function () use (&$calls): array {
            $calls[] = 'expensive';

            return ['second' => 'World'];
        },
    ]);

    $props = json_decode($response->body(), true)['props'];

    expect($calls)->toBe(['posts'])
        ->and($props['posts'])->toBe(['first' => 'Hello'])
        ->and($props)->not->toHaveKey('expensive');
});

it('throws for a closure inside a prop and names its path', function (): void {
    $inertia = createInertia();
    $request = new Request(server: ['HTTP_X_INERTIA' => 'true']);

    expect(fn () => $inertia->render($request, 'Posts', [
        'user' => ['posts' => fn (): array => []],
    ]))->toThrow(JsonException::class, 'Closure cannot be written as JSON, at props.user.posts');
});

class RecordingInertiaSsrTransport implements SsrTransportInterface
{
    public ?string $body = null;

    public function post(
        string $url,
        string $body,
    ): ?string {
        $this->body = $body;

        return '{"head":[],"body":"<div>Rendered</div>"}';
    }
}

class NullSsrTransport implements SsrTransportInterface
{
    public function post(
        string $url,
        string $body,
    ): ?string {
        return null;
    }
}

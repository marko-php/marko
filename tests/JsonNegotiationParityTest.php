<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Authentication\Tests\Fixtures\BoundProviderResolver;
use Marko\Authentication\Tests\Fixtures\StatelessFakeGuard;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Core\Container\Container;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\ErrorsSimple\Environment;
use Marko\ErrorsSimple\SimpleErrorHandler;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\ExceptionRenderer;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewarePipeline;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserProvider;

class ParityCapturingErrorHandler extends SimpleErrorHandler
{
    /** @var array<string, string> */
    public array $headersSent = [];

    protected function clearOutputBuffers(): void {}

    protected function setHttpStatusCode(
        int $code,
    ): void {}

    protected function sendHeader(
        string $name,
        string $value,
    ): void {
        $this->headersSent[$name] = $value;
    }
}

/**
 * @param array<string, string> $server
 * @return array<string, string>
 */
function parityServer(
    array $server = [],
): array {
    return [
        'REQUEST_METHOD' => 'POST',
        'REQUEST_URI' => '/',
        'CONTENT_TYPE' => 'application/json',
        ...$server,
    ];
}

function parityGuestAuthManager(): AuthManager
{
    $session = new FakeSession();
    $session->start();

    return new AuthManager(
        config: new AuthConfig(new FakeConfigRepository([
            'authentication.remember.cookie.prefix' => 'remember_',
            'authentication.default.guard' => 'web',
            'authentication.guards' => [
                'web' => ['driver' => 'session', 'provider' => 'users'],
            ],
        ])),
        session: $session,
        providerResolver: BoundProviderResolver::for(new FakeUserProvider()),
        eventDispatcher: new FakeEventDispatcher(),
        cookieJar: new FakeCookieJar(),
        rememberTokenManager: new RememberTokenManager(new FakeClock()),
        objectFactory: new Container(),
        guardDriverRegistry: StatelessFakeGuard::tokenDriverRegistry(),
    );
}

/**
 * @param array<string, string> $server
 */
function parityControllerResponse(
    array $server,
): Response {
    $controller = fn (Request $request): Response => $request->wantsJson()
        ? Response::json(['format' => 'json'])
        : Response::html('<p>html</p>');

    return $controller(new Request(server: $server));
}

/**
 * @param array<string, string> $server
 */
function parityAuthMiddlewareResponse(
    array $server,
): Response {
    $container = new Container();
    $container->instance(
        AuthMiddleware::class,
        new AuthMiddleware(auth: parityGuestAuthManager(), guard: 'web'),
    );

    return new MiddlewarePipeline($container)->process(
        [AuthMiddleware::class],
        new Request(server: $server),
        fn (Request $request): Response => new Response(body: 'success'),
    );
}

/**
 * @param array<string, string> $server
 */
function parityExceptionRendererResponse(
    array $server,
): Response {
    return new ExceptionRenderer()->render(HttpException::notFound(), new Request(server: $server));
}

/**
 * @param array<string, string> $server
 */
function parityErrorHandlerContentType(
    array $server,
): ?string {
    $handler = new ParityCapturingErrorHandler(
        new Environment(sapi: 'fpm-fcgi', envVars: ['MARKO_ENV' => 'production'], server: $server),
        new FakeClock(),
    );

    ob_start();
    $handler->handleException(HttpException::notFound());
    ob_end_clean();

    return $handler->headersSent['Content-Type'] ?? null;
}

/**
 * @param array<string, string> $server
 */
function parityBootstrapBody(
    array $server,
): string {
    $keys = ['HTTP_ACCEPT', 'CONTENT_TYPE', 'HTTP_CONTENT_TYPE'];
    $saved = array_intersect_key($_SERVER, array_flip($keys));
    $originalLog = ini_get('error_log');
    $logFile = sys_get_temp_dir() . '/marko-parity-log-' . bin2hex(random_bytes(8));

    foreach ($keys as $key) {
        unset($_SERVER[$key]);
    }

    foreach (array_intersect_key($server, array_flip($keys)) as $key => $value) {
        $_SERVER[$key] = $value;
    }

    ini_set('error_log', $logFile);
    ob_start();

    try {
        new BootstrapErrorHandler(new AppEnvironment(['APP_ENV' => 'production']))->handle(
            new RuntimeException('boom'),
        );
    } finally {
        $output = (string) ob_get_clean();
        ini_set('error_log', (string) $originalLog);

        if (is_file($logFile)) {
            unlink($logFile);
        }

        foreach ($keys as $key) {
            unset($_SERVER[$key]);
        }

        foreach ($saved as $key => $value) {
            $_SERVER[$key] = $value;
        }
    }

    return $output;
}

function parityFormatOfContentType(
    ?string $contentType,
): string {
    return match (true) {
        str_contains((string) $contentType, 'application/json') => 'json',
        str_contains((string) $contentType, 'text/html') => 'html',
        default => 'other',
    };
}

/**
 * @param array<string, string> $server
 * @return array<string, string>
 */
function parityFormats(
    array $server,
): array {
    $auth = parityAuthMiddlewareResponse($server);

    return [
        'controller' => parityFormatOfContentType(
            parityControllerResponse($server)->headers()['Content-Type'] ?? null,
        ),
        'auth' => match (true) {
            $auth->statusCode() === 401
            && parityFormatOfContentType($auth->headers()['Content-Type'] ?? null) === 'json' => 'json',
            $auth->statusCode() === 302
            && ($auth->headers()['Location'] ?? null) === '/login' => 'html',
            default => 'other',
        },
        'renderer' => parityFormatOfContentType(
            parityExceptionRendererResponse($server)->headers()['Content-Type'] ?? null,
        ),
        'errors-simple' => parityFormatOfContentType(parityErrorHandlerContentType($server)),
        'bootstrap' => match (parityBootstrapBody($server)) {
            '{"message":"Server Error"}' => 'json',
            "Server Error\n" => 'html',
            default => 'other',
        },
    ];
}

it('answers in the same format everywhere', function (array $server, string $expected): void {
    expect(parityFormats(parityServer($server)))->toBe([
        'controller' => $expected,
        'auth' => $expected,
        'renderer' => $expected,
        'errors-simple' => $expected,
        'bootstrap' => $expected,
    ]);
})->with([
    'JSON body with Accept */*' => [['HTTP_ACCEPT' => '*/*'], 'json'],
    'JSON refused with q=0' => [['HTTP_ACCEPT' => 'application/json;q=0'], 'html'],
    'HTML preferred over JSON' => [['HTTP_ACCEPT' => 'text/html, application/json;q=0.5'], 'html'],
    'HTML and JSON equally acceptable' => [['HTTP_ACCEPT' => 'text/html, application/json'], 'json'],
    'upper-case media type' => [['HTTP_ACCEPT' => 'Application/JSON'], 'json'],
]);

it('answers a JSON POST without an Accept header with JSON everywhere', function (): void {
    $server = parityServer();

    $authResponse = parityAuthMiddlewareResponse($server);

    expect(parityControllerResponse($server)->headers()['Content-Type'])->toBe('application/json')
        ->and($authResponse->statusCode())->toBe(401)
        ->and($authResponse->headers()['Content-Type'])->toBe('application/json')
        ->and($authResponse->headers())->not->toHaveKey('Location')
        ->and(parityExceptionRendererResponse($server)->headers()['Content-Type'])->toBe('application/json')
        ->and(parityErrorHandlerContentType($server))->toContain('application/json');
});

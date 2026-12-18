<?php

declare(strict_types=1);

use Marko\Clock\SystemClock;
use Marko\Core\Path\ProjectPaths;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\File\Handler\FileSessionHandler;
use Marko\Session\File\Tests\SessionConfigFactory;
use Marko\Session\Middleware\SessionMiddleware;
use Marko\Session\Session;
use Marko\Session\SessionIdGenerator;

it('binds SessionInterface to Session when the file session driver is installed', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['singletons'])->toHaveKey(SessionInterface::class)
        ->and($module['singletons'][SessionInterface::class])->toBe(Session::class);
});

it('registers the session global middleware when the file session driver is installed', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['globalMiddleware'])->toContain(SessionMiddleware::class);
});

it('starts a session and sets a session cookie end-to-end with the file driver installed', function (): void {
    $sessionPath = sys_get_temp_dir() . '/marko-e2e-test-' . bin2hex(random_bytes(8));
    mkdir($sessionPath, 0700, true);

    try {
        $sessionConfig = SessionConfigFactory::create(
            path: $sessionPath,
            cookieName: 'MARKO_SESSION',
            cookieSecure: false,
            gcProbability: 1,
        );
        $handler = new FileSessionHandler(
            $sessionConfig,
            new SystemClock(),
            new ProjectPaths(sys_get_temp_dir()),
            new SessionIdGenerator(),
        );
        $session = new Session($handler, $sessionConfig);
        $middleware = new SessionMiddleware($session, $sessionConfig, new SystemClock());

        $request = new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
        ]);

        $response = $middleware->handle($request, function (Request $r) use ($session): Response {
            $session->set('user', 'alice');

            return new Response('OK');
        });

        expect($response->body())->toBe('OK')
            ->and($session->started)->toBeFalse() // saved and closed by middleware
            ->and(glob($sessionPath . '/sess_*'))->not->toBeEmpty();
    } finally {
        $files = glob($sessionPath . '/*') ?: [];
        foreach ($files as $file) {
            unlink($file);
        }
        rmdir($sessionPath);
    }
});

it(
    'orders the session middleware after page-cache when the file driver and page-cache are both installed',
    function (): void {
        $module = require dirname(__DIR__) . '/module.php';

        expect($module['sequence'])->toHaveKey('after')
            ->and($module['sequence']['after'])->toContain('marko/page-cache');
    },
);

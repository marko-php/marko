<?php

declare(strict_types=1);

namespace Marko\Forms\Tests\Feature\ExpiredCsrfRouting;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Forms\ExpiredCsrfTokenResponder;
use Marko\Forms\SessionFlashedFormState;
use Marko\Forms\Tests\Fixtures\FixedCsrfTokenManager;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteDefinition;
use Marko\Routing\Router;
use Marko\Routing\RoutingBootstrapper;
use Marko\Security\Contracts\CsrfTokenManagerInterface;
use Marko\Security\Middleware\CsrfMiddleware;
use Marko\Session\Contracts\FlashDataInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Flash\SessionFlashData;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeSession;

class RegisterController
{
    public function store(): Response
    {
        return new Response('registered');
    }
}

/**
 * Boot the real routing stack with marko/forms as a discovered module and the
 * real CsrfMiddleware in front of the route.
 */
function csrfRouter(
    FakeSession $session,
    bool $redirectExpired,
): Router {
    $preferenceRegistry = new PreferenceRegistry();
    $container = new Container($preferenceRegistry);
    $container->instance(ContainerInterface::class, $container);
    $container->instance(SessionInterface::class, $session);
    $container->instance(CsrfTokenManagerInterface::class, new FixedCsrfTokenManager('good-token'));
    $container->bind(FlashDataInterface::class, SessionFlashData::class);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'forms.never_flash' => ['password'],
        'forms.fallback_redirect' => '/',
        'forms.csrf_expired.redirect' => $redirectExpired,
        'forms.csrf_expired.message' => 'Your session expired. Please try again.',
        'session.driver' => 'array',
        'session.lifetime' => 120,
        'session.expire_on_close' => false,
        'session.path' => '/tmp',
        'session.cookie.name' => 'marko_session',
        'session.cookie.path' => '/',
        'session.cookie.domain' => '',
        'session.cookie.secure' => false,
        'session.cookie.httponly' => true,
        'session.cookie.samesite' => 'lax',
        'session.gc_probability' => 2,
        'session.gc_divisor' => 100,
    ]));

    $router = new RoutingBootstrapper(
        modules: [new ModuleManifest(name: 'marko/forms', version: '1.0.0', path: dirname(__DIR__, 2))],
        container: $container,
        preferenceRegistry: $preferenceRegistry,
        classFileParser: new ClassFileParser(),
    )->boot([CsrfMiddleware::class]);

    $container->get(RouteCollection::class)->add(new RouteDefinition(
        method: 'POST',
        path: '/register',
        controller: RegisterController::class,
        action: 'store',
    ));

    return $router;
}

/**
 * @param array<string, string> $headers HTTP_* server keys
 */
function staleTokenPost(
    array $headers = [],
): Request {
    return new Request(
        server: [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/register',
            'HTTP_HOST' => 'example.com',
            'HTTP_REFERER' => 'https://example.com/register',
            ...$headers,
        ],
        post: ['_token' => 'stale-token', 'name' => 'Ann', 'password' => 'hunter2'],
    );
}

describe('a form post with a bad CSRF token through Router::handle()', function (): void {
    it(
        'sends a post with a bad token back through the router when enabled, and answers 419 by default',
        function (): void {
            $session = new FakeSession();
            $session->start();

            $redirected = csrfRouter($session, redirectExpired: true)->handle(staleTokenPost());
            $session->save();
            $session->start();
            $state = new SessionFlashedFormState(new SessionFlashData($session), $session);

            $defaultSession = new FakeSession();
            $defaultSession->start();
            $default = csrfRouter($defaultSession, redirectExpired: false)->handle(staleTokenPost());

            expect($redirected->statusCode())->toBe(303)
                ->and($redirected->headers()['Location'])->toBe('/register')
                ->and($state->errors()->all())->toBe([
                    ExpiredCsrfTokenResponder::ERROR_KEY => ['Your session expired. Please try again.'],
                ])
                ->and($state->old('name'))->toBe('Ann')
                ->and($state->old('_token'))->toBeNull()
                ->and($state->old('password'))->toBeNull()
                ->and($default->statusCode())->toBe(419);
        },
    );

    it('keeps the 419 for a post that wants JSON when enabled', function (): void {
        $session = new FakeSession();
        $session->start();

        $response = csrfRouter($session, redirectExpired: true)->handle(
            staleTokenPost(['HTTP_ACCEPT' => 'application/json']),
        );
        $session->save();
        $session->start();
        $state = new SessionFlashedFormState(new SessionFlashData($session), $session);

        expect($response->statusCode())->toBe(419)
            ->and($state->hasErrors())->toBeFalse();
    });
});

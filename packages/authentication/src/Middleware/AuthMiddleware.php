<?php

declare(strict_types=1);

namespace Marko\Authentication\Middleware;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Authentication\Contracts\StatelessGuardInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\UnauthenticatedException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;
use Marko\Session\Exceptions\NoDriverException;

/**
 * Lets authenticated requests through.
 *
 * An unauthenticated request throws a 401 UnauthenticatedException, which the routing
 * pipeline renders through ExceptionRenderer as JSON or HTML according to
 * Request::wantsJson(). The one exception is a browser request on a
 * stateful guard: it is redirected to `redirectTo` when one is set. Before the
 * redirect the requested URL is remembered through IntendedUrlInterface, so the
 * login can send the user back with pull(). Without an `intendedUrl` nothing is
 * remembered.
 *
 * A stateless guard (StatelessGuardInterface, e.g. the token guard) never
 * redirects, since its API clients cannot follow a login redirect, and its
 * 401 carries the guard's WWW-Authenticate challenge. A request that wants
 * JSON (Request::wantsJson()) never redirects either, whatever the guard.
 */
readonly class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AuthManager $auth,
        private ?string $guard = null,
        private ?string $redirectTo = '/login',
        private ?IntendedUrlInterface $intendedUrl = null,
    ) {}

    /**
     * @throws AuthException|ConfigNotFoundException|NoDriverException|UnauthenticatedException
     */
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $guard = $this->auth->guard($this->guard);

        if ($guard->check()) {
            return $next($request);
        }

        if (
            !$guard instanceof StatelessGuardInterface
            && $this->redirectTo !== null
            && !$request->wantsJson()
        ) {
            $this->intendedUrl?->remember($request);

            return Response::redirect($this->redirectTo);
        }

        throw UnauthenticatedException::forGuard($guard);
    }
}

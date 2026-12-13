<?php

declare(strict_types=1);

namespace Marko\Authentication\Middleware;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;
use Marko\Session\Exceptions\NoDriverException;

/**
 * Lets guests through and redirects a signed-in user to `redirectTo`.
 *
 * The module sets `redirectTo` from `authentication.redirects.home`. The default
 * here only applies to a middleware built by hand.
 */
readonly class GuestMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AuthManager $auth,
        private string $redirectTo = '/',
        private ?string $guard = null,
    ) {}

    /**
     * @throws AuthException|ConfigNotFoundException|NoDriverException
     */
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        $guard = $this->auth->guard($this->guard);

        if ($guard->guest()) {
            return $next($request);
        }

        return Response::redirect($this->redirectTo);
    }
}

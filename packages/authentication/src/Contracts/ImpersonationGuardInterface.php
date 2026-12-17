<?php

declare(strict_types=1);

namespace Marko\Authentication\Contracts;

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\Exceptions\AuthException;

/**
 * A guard that lets an administrator act as another user of the same guard and return
 * to their own account.
 *
 * SessionGuard implements it. Stateless guards keep no session to switch, so they do not:
 * use AuthManager::impersonationGuard(), which fails loudly for a guard without it.
 *
 * While impersonating, user() and id() answer with the target, so existing code sees the
 * target without a change. Who may impersonate whom is the application's decision.
 */
interface ImpersonationGuardInterface extends GuardInterface
{
    /**
     * Act as $target. A new session ID is issued and the old session deleted; a pending
     * login challenge and the password confirmation are forgotten. ImpersonationStartedEvent
     * is dispatched; LoginEvent is not, and no remember token is touched.
     *
     * @throws AuthException When nobody is signed in, an impersonation is already active,
     *                       the target is the signed-in user, or the guard's provider does
     *                       not return the same kind of user for the target's id
     */
    public function impersonate(
        AuthenticatableInterface $target,
    ): void;

    /**
     * Return to the administrator's own account.
     *
     * @throws AuthException
     */
    public function stopImpersonating(): void;

    /**
     * The administrator behind the impersonated user, or null when nobody is impersonated.
     *
     * @throws AuthException
     */
    public function impersonator(): ?AuthenticatableInterface;

    /**
     * @throws AuthException
     */
    public function isImpersonating(): bool;
}

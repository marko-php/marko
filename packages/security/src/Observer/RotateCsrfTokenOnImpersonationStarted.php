<?php

declare(strict_types=1);

namespace Marko\Security\Observer;

use Marko\Authentication\Event\ImpersonationStartedEvent;
use Marko\Core\Attributes\Observer;
use Marko\Security\Contracts\CsrfTokenManagerInterface;
use Random\RandomException;

/**
 * Issues a new CSRF token when an administrator starts acting as another user.
 *
 * The session ID is regenerated but the session data carries over, so without this
 * a CSRF token the administrator already holds (in a page or form still open) would
 * stay valid for the impersonated session.
 *
 * ImpersonationStartedEvent comes from marko/authentication; without that package
 * installed it is never dispatched and this observer never runs.
 */
#[Observer(event: ImpersonationStartedEvent::class)]
readonly class RotateCsrfTokenOnImpersonationStarted
{
    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {}

    /**
     * @throws RandomException
     */
    public function handle(
        ImpersonationStartedEvent $event,
    ): void {
        $this->csrfTokenManager->regenerate();
    }
}

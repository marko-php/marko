<?php

declare(strict_types=1);

namespace Marko\Security\Observer;

use Marko\Authentication\Event\ImpersonationStoppedEvent;
use Marko\Core\Attributes\Observer;
use Marko\Security\Contracts\CsrfTokenManagerInterface;
use Random\RandomException;

/**
 * Issues a new CSRF token when an impersonation ends and the administrator is back.
 *
 * The session ID is regenerated but the session data carries over, so without this
 * a CSRF token the impersonated user held (in a page or form still open) would stay
 * valid for the administrator.
 *
 * ImpersonationStoppedEvent comes from marko/authentication; without that package
 * installed it is never dispatched and this observer never runs.
 */
#[Observer(event: ImpersonationStoppedEvent::class)]
readonly class RotateCsrfTokenOnImpersonationStopped
{
    public function __construct(
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {}

    /**
     * @throws RandomException
     */
    public function handle(
        ImpersonationStoppedEvent $event,
    ): void {
        $this->csrfTokenManager->regenerate();
    }
}

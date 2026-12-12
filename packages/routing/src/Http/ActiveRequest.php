<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Core\Contracts\ResettableInterface;
use Override;

/**
 * Says whether an HTTP request is being handled, and which one.
 *
 * The Router marks it in handle(), before any middleware runs, for matched and
 * unmatched routes alike. A guard uses it to tell a console command or a queue
 * job (no request) from a request whose middleware has not run yet, which the
 * request that middleware records cannot do.
 *
 * It holds the request as the router received it. It is not cleared when
 * handle() returns, because a streamed response is sent after that and a guard
 * asked then must not look logged out. RequestStateResetter clears it before the
 * next request, like every other ResettableInterface instance.
 */
class ActiveRequest implements ResettableInterface
{
    private ?Request $request = null;

    public function begin(
        Request $request,
    ): void {
        $this->request = $request;
    }

    public function get(): ?Request
    {
        return $this->request;
    }

    public function isActive(): bool
    {
        return $this->request !== null;
    }

    #[Override]
    public function reset(): void
    {
        $this->request = null;
    }
}

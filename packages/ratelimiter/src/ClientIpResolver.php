<?php

declare(strict_types=1);

namespace Marko\RateLimiter;

use Marko\RateLimiter\Exceptions\ClientIpException;
use Marko\Routing\Http\Request;

readonly class ClientIpResolver
{
    /**
     * Resolve the client IP from the request.
     *
     * This is Request::ip(): the visitor's address behind a proxy listed in
     * routing.trusted_proxies, the peer's address otherwise. A request without
     * an address is refused instead of getting a shared key.
     *
     * @throws ClientIpException
     */
    public function resolve(
        Request $request,
    ): string {
        $address = $request->ip();

        if (
            $address === null
            || $address === ''
        ) {
            throw ClientIpException::missingRemoteAddr();
        }

        return $address;
    }
}

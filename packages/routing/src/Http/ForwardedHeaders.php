<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

/**
 * The header family a trusted proxy writes (`routing.trusted_proxy_headers`).
 */
enum ForwardedHeaders: string
{
    case XForwarded = 'x-forwarded';
    case Forwarded = 'forwarded';
}

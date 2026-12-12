<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    /*
     * Shared secret that protects GET /health. When set, callers must send it
     * in the X-Health-Secret header or the ?secret= query parameter; requests
     * without a matching secret get a 404. Null (or an empty string) leaves
     * the endpoint public.
     */
    'secret' => Env::nullableString('HEALTH_SECRET'),

    /*
     * Class names of the health checks to run, built on the first request to
     * /health. None run by default: the endpoint is public, the cache and
     * filesystem checks write on every call, and a failing check answers 503.
     * Configured checks run before the ones registered in a boot callback.
     */
    'checks' => [
        // \Marko\Health\Checks\DatabaseHealthCheck::class,
        // \Marko\Health\Checks\CacheHealthCheck::class,
        // \Marko\Health\Checks\FilesystemHealthCheck::class,
    ],
];

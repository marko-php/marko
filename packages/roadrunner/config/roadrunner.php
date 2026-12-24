<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    /*
    |--------------------------------------------------------------------------
    | Acknowledged Unsafe Packages
    |--------------------------------------------------------------------------
    |
    | Packages listed here are known to be unsafe under a long-running worker
    | (see Marko\Roadrunner\GuardRails\UnsafePackageChecker) but are being
    | explicitly acknowledged as installed for a reason unrelated to this
    | worker — e.g. served by a separate FPM pool, a transitive dependency,
    | or a retired endpoint. Acknowledging a package downgrades the boot-time
    | refusal to a warning; it does not remove any per-request protection
    | that package's bridge may still enforce.
    |
    */
    'acknowledged_unsafe_packages' => [],

    /*
    |--------------------------------------------------------------------------
    | Maximum Request Size
    |--------------------------------------------------------------------------
    |
    | Largest request body, in megabytes, that RoadRunner accepts. It is written
    | to http.max_request_size when rr:serve generates .rr.yaml, so oversize
    | bodies are rejected before they reach a PHP worker. RoadRunner's own
    | default is unlimited. Applications accepting uploads above 16 MB must
    | raise it. An existing .rr.yaml is never rewritten: add the line
    | `max_request_size: <MB>` under `http:` by hand.
    |
    */
    'max_request_size' => Env::int('ROADRUNNER_MAX_REQUEST_SIZE', 16, Range::atLeast(1)),
];

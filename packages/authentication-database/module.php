<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Database\Repository\RememberTokenRepository;

return [
    'bindings' => [
        // Per-device remember-me tokens (remember_tokens table) for every session guard. Bound here, unlike the
        // reset tokens marko/authentication chooses itself, because auth:clear-tokens injects the interface.
        RememberTokenStorageInterface::class => RememberTokenRepository::class,
    ],
];

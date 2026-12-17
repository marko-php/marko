<?php

declare(strict_types=1);

use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Database\Repository\DatabasePasswordResetTokenRepository;
use Marko\Authentication\Database\Repository\RememberTokenRepository;

return [
    'bindings' => [
        // Reset tokens in the password_reset_tokens table, instead of marko/authentication's cache fallback.
        PasswordResetTokenRepositoryInterface::class => DatabasePasswordResetTokenRepository::class,
        // Per-device remember-me tokens (remember_tokens table) for every session guard.
        RememberTokenStorageInterface::class => RememberTokenRepository::class,
    ],
];

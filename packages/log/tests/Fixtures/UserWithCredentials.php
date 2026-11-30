<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Fixtures;

/**
 * An entity-like object whose public properties include credentials.
 */
readonly class UserWithCredentials
{
    public function __construct(
        public string $name = 'john',
        public string $password = 'hash-of-hunter2',
        public string $rememberToken = 'remember-abc',
    ) {}
}

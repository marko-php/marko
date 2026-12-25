<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use RuntimeException;

/**
 * A git command that failed, with what git itself said, which may be nothing.
 */
class GitFailure extends RuntimeException
{
    /**
     * @param list<string> $arguments
     */
    public function __construct(
        array $arguments,
        public readonly string $error,
    ) {
        parent::__construct('git ' . implode(' ', $arguments) . " failed: $error");
    }

    /**
     * To put after a message of our own.
     */
    public function reason(): string
    {
        return $this->error === '' ? '' : " ($this->error)";
    }
}

<?php

declare(strict_types=1);

namespace Marko\Tests\PackageApps;

/**
 * Why a package has no case in Cases/. One file per exception in Exceptions/
 * returns one of these, so two pull requests that each delete their own file
 * never conflict.
 */
readonly class PackageException
{
    /**
     * @param string $reason What does not work, in one sentence
     * @param ?int $issue The open issue that fixes the package, or null when it is permanent
     */
    public function __construct(
        public string $reason,
        public ?int $issue = null,
    ) {}
}

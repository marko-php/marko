<?php

declare(strict_types=1);

namespace Marko\Tests\PackageApps;

use Closure;
use Marko\Core\Application;

/**
 * One package's case: how to use its main feature in a real booted app.
 *
 * A case file in Cases/ is named after the package (without `marko/`) and
 * returns one of these. The three checks load the file with `require`, several
 * times per process, so the file must only return the case: no top-level
 * functions, classes or constants. Put classes an app needs into `files`.
 */
readonly class PackageCase
{
    /**
     * @param Closure(Application): void $use Does the main thing and asserts on the result
     * @param list<string> $with Packages the docs tell you to install next to it, without the marko/ prefix
     * @param array<string, string> $env Environment variables, applied over the real ones
     * @param array<string, string> $files Project-relative path => contents
     * @param ?string $requiresExtension PHP extension without which the package cannot be used
     */
    public function __construct(
        public Closure $use,
        public array $with = [],
        public array $env = [],
        public array $files = [],
        public ?string $requiresExtension = null,
    ) {}
}

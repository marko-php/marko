<?php

declare(strict_types=1);

namespace Marko\Testing\Fake\Process;

use SensitiveParameter;
use Time\Duration;

/**
 * A command captured by FakeProcessRunner.
 */
readonly class RecordedProcess
{
    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    public function __construct(
        public array $command,
        public ?Duration $timeout = null,
        public ?string $workingDirectory = null,
        #[SensitiveParameter] public array $env = [],
        #[SensitiveParameter] public ?string $input = null,
    ) {}
}

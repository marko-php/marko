<?php

declare(strict_types=1);

namespace Marko\DevAi\Installation;

use Marko\Core\Command\Output;
use Marko\DevAi\Exceptions\UnreadableConfigException;

class AgentFailureReport
{
    /**
     * Write the agents that could not be configured, in the layout of a CLI error.
     *
     * @param array<string, UnreadableConfigException> $failures agent name => what went wrong
     */
    public static function write(
        array $failures,
        Output $output,
    ): void {
        foreach ($failures as $agentName => $failure) {
            $output->writeLine('');
            $output->writeLine("Error: [$agentName] {$failure->getMessage()}");

            if ($failure->getContext() !== '') {
                $output->writeLine("  Context: {$failure->getContext()}");
            }

            if ($failure->getSuggestion() !== '') {
                $output->writeLine("  Suggestion: {$failure->getSuggestion()}");
            }
        }
    }
}

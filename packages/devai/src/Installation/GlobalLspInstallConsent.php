<?php

declare(strict_types=1);

namespace Marko\DevAi\Installation;

use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Output;
use Marko\DevAi\Process\CommandRunnerInterface;

/**
 * Decides whether Claude Code's LSP dependency (intelephense) may be installed
 * globally with npm. A global install touches the machine outside the project, so
 * it needs the user's consent.
 */
readonly class GlobalLspInstallConsent
{
    public function __construct(
        private ConfirmationPrompterInterface $confirmationPrompter,
        private CommandRunnerInterface $commandRunner,
    ) {}

    /**
     * Returns true when the global install must be skipped. Nothing is asked and false is
     * returned with --yes, when Claude Code is not selected, or when there is nothing to
     * install (intelephense already on PATH, or npm missing, which fails loudly later).
     * When the session is not interactive, $installWhenNonInteractive decides: true keeps
     * installing silently, false skips and prints how to install it later.
     *
     * @param list<string> $selectedAgents
     */
    public function declines(
        array $selectedAgents,
        bool $assumeYes,
        bool $installWhenNonInteractive,
        Output $output,
    ): bool {
        if (
            $assumeYes
            || !in_array('claude-code', $selectedAgents, true)
            || $this->commandRunner->isOnPath('intelephense')
            || !$this->commandRunner->isOnPath('npm')
        ) {
            return false;
        }

        $package = IntelephenseEnsurer::PACKAGE;

        $install = $this->confirmationPrompter->isInteractive()
            ? $this->confirmationPrompter->confirm(
                "Claude Code's PHP language server needs intelephense. Install $package globally with `npm install -g`?",
                default: true,
            )
            : $installWhenNonInteractive;

        if ($install) {
            return false;
        }

        $output->writeLine("Skipping intelephense. Install it later with `npm install -g $package`.");

        return true;
    }
}

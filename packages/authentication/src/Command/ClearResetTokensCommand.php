<?php

declare(strict_types=1);

namespace Marko\Authentication\Command;

use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;

/** @noinspection PhpUnused */
#[Command(
    name: 'auth:clear-reset-tokens',
    description: 'Delete password reset tokens older than authentication.password_reset.expire_seconds',
    destructive: true,
)]
readonly class ClearResetTokensCommand implements CommandInterface
{
    public function __construct(
        private PasswordResetTokenRepositoryInterface $passwordResetTokenRepository,
        private AuthConfig $authConfig,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $before = Durations::before($this->clock->now(), $this->authConfig->passwordResetExpire());
        $count = $this->passwordResetTokenRepository->deleteExpired($before);

        if ($count === 0) {
            $output->writeLine('No expired password reset tokens to clear.');
        } else {
            $output->writeLine("Cleared $count expired password reset token(s).");
        }

        return 0;
    }
}

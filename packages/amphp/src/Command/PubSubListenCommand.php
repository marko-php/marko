<?php

declare(strict_types=1);

namespace Marko\Amphp\Command;

use Marko\Amphp\AmphpConfig;
use Marko\Amphp\EventLoopRunner;
use Marko\Amphp\Exceptions\AmphpException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\SubscriberInterface;

/** @noinspection PhpUnused */
#[Command(name: 'pubsub:listen', description: 'Start the pub/sub listener')]
readonly class PubSubListenCommand implements CommandInterface
{
    public function __construct(
        private EventLoopRunner $runner,
        private AmphpConfig $amphpConfig,
        private SubscriberInterface $subscriber,
        private MessageHandlerInterface $messageHandler,
    ) {}

    /**
     * @throws AmphpException|ConfigNotFoundException|PubSubException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $channels = $this->amphpConfig->channels();

        if ($channels === []) {
            throw AmphpException::noChannelsConfigured();
        }

        $subscription = $this->subscriber->subscribe(...$channels);

        $stopping = false;
        $ended = false;

        $shutdown = function () use ($subscription, &$stopping): void {
            if ($stopping) {
                return;
            }

            $stopping = true;

            // Scheduled before cancel(): cancelling can wait on the server and hang
            $this->runner->delay(
                (float) $this->amphpConfig->shutdownTimeout(),
                function (): void {
                    $this->runner->stop();
                },
            );
            $subscription->cancel();
        };

        $this->runner->onSignal(SIGINT, $shutdown);
        $this->runner->onSignal(SIGTERM, $shutdown);

        // A call, because a signal can set $stopping while the handler is suspended
        $isStopping = function () use (&$stopping): bool {
            return $stopping;
        };

        $this->runner->queue(function () use ($subscription, $isStopping, &$ended): void {
            foreach ($subscription->getIterator() as $message) {
                if ($isStopping()) {
                    break;
                }

                $this->messageHandler->handle($message);

                if ($isStopping()) {
                    break;
                }
            }

            $ended = true;
            $this->runner->stop();
        });

        $output->writeLine('Starting pub/sub listener...');
        $output->writeLine('Press Ctrl+C to stop.');
        $this->runner->run();

        if (
            $ended
            && !$stopping
        ) {
            $output->writeLine('Subscription ended without a stop signal. Listener stopped.');

            return 1;
        }

        $output->writeLine('Listener stopped.');

        return 0;
    }
}

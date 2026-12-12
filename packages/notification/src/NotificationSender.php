<?php

declare(strict_types=1);

namespace Marko\Notification;

use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Exceptions\ChannelException;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\Job\SendNotificationJob;
use Marko\Queue\QueueInterface;
use Throwable;

readonly class NotificationSender implements NotificationSenderInterface
{
    public function __construct(
        private NotificationManager $manager,
        private ?QueueInterface $queue = null,
        private ChannelResolver $channelResolver = new ChannelResolver(),
    ) {}

    /**
     * Send a notification to the given notifiable(s) on every channel it declares.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException|ChannelException
     */
    public function send(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void {
        $notifiables = is_array($notifiables) ? $notifiables : [$notifiables];

        $channelRecipients = $this->channelResolver->resolve($notifiables, $notification);

        foreach ($channelRecipients as $channelName => $recipients) {
            $this->sendOn($recipients, $notification, $channelName);
        }
    }

    /**
     * Send a notification to the given notifiable(s) on one channel, whatever channels the notification declares.
     *
     * Uses the batch path when the channel supports it and there are multiple recipients; otherwise sends
     * per recipient. Every delivery, direct or queued, goes through here.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException|ChannelException
     */
    public function sendOn(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
        string $channel,
    ): void {
        $recipients = is_array($notifiables) ? $notifiables : [$notifiables];
        $channelInstance = $this->manager->channel($channel);

        if (
            $channelInstance instanceof BatchChannelInterface
            && count($recipients) > 1
        ) {
            try {
                $channelInstance->sendMany($recipients, $notification);
            } catch (ChannelException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw NotificationException::sendFailed($channel, $e->getMessage());
            }

            return;
        }

        foreach ($recipients as $notifiable) {
            try {
                $channelInstance->send($notifiable, $notification);
            } catch (ChannelException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw NotificationException::sendFailed($channel, $e->getMessage());
            }
        }
    }

    /**
     * Queue a notification for later sending, as one job per channel and recipient (one job per
     * recipients list for a channel that sends in batches), so a failed job retries alone.
     *
     * The channels are decided now, not when the worker runs. No channel is built.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException When queue is not available, or a channel is not registered
     */
    public function queue(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
    ): void {
        if ($this->queue === null) {
            throw NotificationException::noQueueAvailable();
        }

        $notifiables = is_array($notifiables) ? $notifiables : [$notifiables];
        $jobs = [];

        foreach ($this->channelResolver->resolve($notifiables, $notification) as $channelName => $recipients) {
            if ($this->manager->isBatchChannel($channelName)) {
                $jobs[] = new SendNotificationJob($recipients, $notification, $channelName);

                continue;
            }

            foreach ($recipients as $notifiable) {
                $jobs[] = new SendNotificationJob($notifiable, $notification, $channelName);
            }
        }

        foreach ($jobs as $job) {
            $this->queue->push($job);
        }
    }
}

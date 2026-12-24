<?php

declare(strict_types=1);

namespace Marko\Notification;

use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Contracts\NotificationSenderInterface;
use Marko\Notification\Contracts\OnceNotificationInterface;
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
        private ?NotificationClaimStoreInterface $notificationClaimStore = null,
    ) {}

    /**
     * Send a notification to the given notifiable(s) on every channel it declares.
     *
     * A OnceNotificationInterface is delivered once per recipient and channel. What the claim store throws
     * reaches the caller unchanged.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException|ChannelException|Throwable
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
     * For a OnceNotificationInterface the sender claims before each channel send, skips what is already
     * claimed and releases the claim when the send fails.
     *
     * @param NotifiableInterface|array<NotifiableInterface> $notifiables
     * @throws NotificationException|ChannelException|Throwable
     */
    public function sendOn(
        NotifiableInterface|array $notifiables,
        NotificationInterface $notification,
        string $channel,
    ): void {
        $recipients = is_array($notifiables) ? $notifiables : [$notifiables];

        if ($notification instanceof OnceNotificationInterface) {
            $claimStore = $this->claimStoreFor($notification);
            $this->deliverOnce($claimStore, $this->manager->channel($channel), $recipients, $notification, $channel);

            return;
        }

        $this->deliver($this->manager->channel($channel), $recipients, $notification, $channel);
    }

    /**
     * @throws NotificationException When there is no claim store
     */
    private function claimStoreFor(
        OnceNotificationInterface $notification,
    ): NotificationClaimStoreInterface {
        return $this->notificationClaimStore
            ?? throw NotificationException::noClaimStore($notification::class);
    }

    /**
     * Call the channel, as one batch when it sends in batches and there are several recipients.
     *
     * @param array<NotifiableInterface> $recipients
     * @throws NotificationException|ChannelException
     */
    private function deliver(
        ChannelInterface $channelInstance,
        array $recipients,
        NotificationInterface $notification,
        string $channel,
    ): void {
        if (
            $channelInstance instanceof BatchChannelInterface
            && count($recipients) > 1
        ) {
            try {
                $channelInstance->sendMany($recipients, $notification);
            } catch (ChannelException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw NotificationException::sendFailed(channel: $channel, reason: $e->getMessage());
            }

            return;
        }

        foreach ($recipients as $notifiable) {
            try {
                $channelInstance->send($notifiable, $notification);
            } catch (ChannelException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw NotificationException::sendFailed(channel: $channel, reason: $e->getMessage());
            }
        }
    }

    /**
     * Deliver to the recipients that no earlier delivery claimed. A batch channel with several recipients
     * claims for all of them first and sends once; any other channel claims and sends one recipient at a time.
     *
     * @param array<NotifiableInterface> $recipients
     * @throws NotificationException|ChannelException|Throwable
     */
    private function deliverOnce(
        NotificationClaimStoreInterface $claimStore,
        ChannelInterface $channelInstance,
        array $recipients,
        OnceNotificationInterface $notification,
        string $channel,
    ): void {
        $groups = ($channelInstance instanceof BatchChannelInterface && count($recipients) > 1)
            ? [$recipients]
            : array_map(fn (NotifiableInterface $notifiable): array => [$notifiable], $recipients);

        foreach ($groups as $group) {
            $claims = $this->claimAll($claimStore, $group, $notification, $channel);

            if ($claims === []) {
                continue;
            }

            try {
                $this->deliver(
                    $channelInstance,
                    array_column($claims, 'notifiable'),
                    $notification,
                    $channel,
                );
            } catch (Throwable $e) {
                $this->releaseAll($claimStore, $claims, $channel, $e);
            }
        }
    }

    /**
     * Claim for every recipient and return the claims this call made. When anything throws halfway, the
     * claims already made are released.
     *
     * @param array<NotifiableInterface> $recipients
     * @return list<array{notifiable: NotifiableInterface, onceKey: string}>
     * @throws NotificationException|Throwable
     */
    private function claimAll(
        NotificationClaimStoreInterface $claimStore,
        array $recipients,
        OnceNotificationInterface $notification,
        string $channel,
    ): array {
        $claims = [];

        try {
            foreach ($recipients as $notifiable) {
                $onceKey = $notification->onceKey($notifiable);

                if ($onceKey === '') {
                    throw NotificationException::emptyOnceKey($notification::class);
                }

                if ($claimStore->claim($onceKey, $notifiable, $channel)) {
                    $claims[] = ['notifiable' => $notifiable, 'onceKey' => $onceKey];
                }
            }
        } catch (Throwable $e) {
            $this->releaseAll($claimStore, $claims, $channel, $e);
        }

        return $claims;
    }

    /**
     * Give up the claims after a failure, then throw the failure.
     *
     * @param list<array{notifiable: NotifiableInterface, onceKey: string}> $claims
     * @throws NotificationException|Throwable
     */
    private function releaseAll(
        NotificationClaimStoreInterface $claimStore,
        array $claims,
        string $channel,
        Throwable $error,
    ): never {
        $notReleased = null;

        foreach ($claims as $claim) {
            try {
                $claimStore->release($claim['onceKey'], $claim['notifiable'], $channel);
            } catch (Throwable $releaseError) {
                $notReleased ??= [$claim['onceKey'], $releaseError];
            }
        }

        if ($notReleased !== null) {
            throw NotificationException::claimNotReleased(
                channel: $channel,
                onceKey: $notReleased[0],
                sendError: $error,
                releaseError: $notReleased[1],
            );
        }

        throw $error;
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

        if ($notification instanceof OnceNotificationInterface) {
            $this->claimStoreFor($notification);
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

<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Claim;

use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\Database\Config\NotificationDatabaseConfig;
use Psr\Clock\ClockInterface;

/**
 * Keeps claims in the notification_claims table (see the NotificationClaim entity for the key). Claim times are
 * written in the database timezone.
 */
readonly class DatabaseNotificationClaimStore implements NotificationClaimStoreInterface
{
    private const string TABLE = 'notification_claims';

    private const int CLEANUP_BATCH_SIZE = 100;

    private const int SECONDS_PER_DAY = 86400;

    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
        private NotificationDatabaseConfig $notificationDatabaseConfig,
    ) {}

    /**
     * Each new claim also deletes a small batch of expired ones, so no scheduled command is needed. The cleanup
     * comes first, so an error in it leaves no claim behind.
     *
     * @throws ConfigException|ConfigNotFoundException
     */
    public function claim(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): bool {
        $retentionDays = $this->notificationDatabaseConfig->claimRetentionDays();

        if ($retentionDays !== null) {
            $this->deleteExpired($this->cutoff($retentionDays));
        }

        if ($this->insertClaim($onceKey, $notifiable, $channel)) {
            return true;
        }

        if ($retentionDays === null) {
            return false;
        }

        $renewed = $this->renewExpired(
            $this->claimIdFor($onceKey, $notifiable, $channel),
            $this->cutoff($retentionDays),
        );

        if ($renewed) {
            return true;
        }

        // Between the first insert and the renewal, another process can clean up the expired row. Without this
        // second insert claim() would answer "already claimed" although no claim exists, and the notification
        // would never be sent, without an error.
        return $this->insertClaim($onceKey, $notifiable, $channel);
    }

    public function release(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): void {
        $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id = ?",
            [$this->claimIdFor($onceKey, $notifiable, $channel)],
        );
    }

    /**
     * Delete a small batch of expired claims, oldest first. The delete checks the age again because another
     * process can have renewed a row between the two statements.
     */
    private function deleteExpired(
        string $cutoff,
    ): void {
        $rows = $this->connection->query(
            "SELECT id FROM {$this->table()} WHERE claimed_at < ? ORDER BY claimed_at, id LIMIT "
            . self::CLEANUP_BATCH_SIZE,
            [$cutoff],
        );

        if ($rows === []) {
            return;
        }

        $ids = array_column($rows, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $this->connection->execute(
            "DELETE FROM {$this->table()} WHERE id IN ($placeholders) AND claimed_at < ?",
            [...$ids, $cutoff],
        );
    }

    /**
     * Insert the claim unless it exists. True when this call added the row.
     */
    private function insertClaim(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): bool {
        $notifiableType = $notifiable->getNotifiableType();
        $notifiableId = (string) $notifiable->getNotifiableId();

        // MySQL has no ON CONFLICT. A no-op update reports 0 affected rows for a duplicate and 1 for a new row,
        // and unlike INSERT IGNORE it does not hide other errors, such as a value that is too long.
        $onDuplicate = $this->connection->driverName() === 'mysql'
            ? 'ON DUPLICATE KEY UPDATE id = id'
            : 'ON CONFLICT (id) DO NOTHING';

        $inserted = $this->connection->execute(
            "INSERT INTO {$this->table()} (id, once_key, notifiable_type, notifiable_id, channel, claimed_at) "
            . "VALUES (?, ?, ?, ?, ?, ?) $onDuplicate",
            [
                $this->claimId($onceKey, $notifiableType, $notifiableId, $channel),
                $onceKey,
                $notifiableType,
                $notifiableId,
                $channel,
                $this->databaseTimezoneConfig->format($this->clock->now()),
            ],
        );

        return $inserted === 1;
    }

    /**
     * Renew a claim that is expired but was not deleted yet, because each cleanup takes only a small batch. The
     * database lets only one process win this update.
     */
    private function renewExpired(
        string $id,
        string $cutoff,
    ): bool {
        $renewed = $this->connection->execute(
            "UPDATE {$this->table()} SET claimed_at = ? WHERE id = ? AND claimed_at < ?",
            [$this->databaseTimezoneConfig->format($this->clock->now()), $id, $cutoff],
        );

        return $renewed === 1;
    }

    /**
     * A claim is expired when it is older than the cutoff, not when it is exactly that old.
     */
    private function cutoff(
        int $retentionDays,
    ): string {
        $now = $this->clock->now();

        return $this->databaseTimezoneConfig->format(
            $now->setTimestamp($now->getTimestamp() - $retentionDays * self::SECONDS_PER_DAY),
        );
    }

    private function claimIdFor(
        string $onceKey,
        NotifiableInterface $notifiable,
        string $channel,
    ): string {
        return $this->claimId(
            $onceKey,
            $notifiable->getNotifiableType(),
            (string) $notifiable->getNotifiableId(),
            $channel,
        );
    }

    private function claimId(
        string $onceKey,
        string $notifiableType,
        string $notifiableId,
        string $channel,
    ): string {
        return hash('sha256', serialize([$onceKey, $notifiableType, $notifiableId, $channel]));
    }

    private function table(): string
    {
        return $this->connection->quoteIdentifier(self::TABLE);
    }
}

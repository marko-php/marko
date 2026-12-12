<?php

declare(strict_types=1);

namespace Marko\Notification\Channel;

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\TransactionInterface;
use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\ChannelException;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use Throwable;

/**
 * Stores notifications in the notifications table. created_at is written in the
 * database timezone (`database.timezone`, UTC by default).
 */
class DatabaseChannel implements ChannelInterface, BatchChannelInterface
{
    /**
     * Maximum rows per INSERT statement to keep placeholder count within driver limits.
     * 7 columns × 500 rows = 3500 placeholders (safely under the 65535 MySQL/PDO limit).
     */
    private const int ROWS_PER_CHUNK = 500;

    private const string TABLE = 'notifications';

    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
        private DatabaseTimezoneConfig $databaseTimezoneConfig,
    ) {}

    /**
     * Persist the notification to the database.
     *
     * @throws ChannelException On database insert failure
     */
    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void {
        $data = $notification->toDatabase($notifiable);

        try {
            $this->connection->execute(
                $this->insertInto() . '(?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->generateUuid(),
                    $notification::class,
                    $notifiable->getNotifiableType(),
                    (string) $notifiable->getNotifiableId(),
                    json_encode($data, JSON_THROW_ON_ERROR),
                    null,
                    $this->databaseTimezoneConfig->format($this->clock->now()),
                ],
            );
        } catch (Throwable $e) {
            throw ChannelException::deliveryFailed('database', $e->getMessage());
        }
    }

    /**
     * Persist notifications for multiple notifiables using chunked multi-row INSERTs.
     *
     * @param array<NotifiableInterface> $notifiables
     * @throws ChannelException On batch insert failure
     */
    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void {
        $chunks = array_chunk($notifiables, self::ROWS_PER_CHUNK);

        $insertChunks = function () use ($chunks, $notification): void {
            foreach ($chunks as $chunk) {
                $placeholderRow = '(?, ?, ?, ?, ?, ?, ?)';
                $placeholders = implode(', ', array_fill(0, count($chunk), $placeholderRow));

                $sql = $this->insertInto() . $placeholders;

                $bindings = [];
                foreach ($chunk as $notifiable) {
                    $data = $notification->toDatabase($notifiable);
                    $bindings[] = $this->generateUuid();
                    $bindings[] = $notification::class;
                    $bindings[] = $notifiable->getNotifiableType();
                    $bindings[] = (string) $notifiable->getNotifiableId();
                    $bindings[] = json_encode($data, JSON_THROW_ON_ERROR);
                    $bindings[] = null;
                    $bindings[] = $this->databaseTimezoneConfig->format($this->clock->now());
                }

                $this->connection->execute($sql, $bindings);
            }
        };

        try {
            // One chunk is one statement, atomic by itself. Several chunks run in a transaction so a failed
            // batch leaves no rows behind for the retry of the job to store a second time. A connection
            // without transactions (only test doubles) runs the statements directly.
            if (
                count($chunks) > 1
                && $this->connection instanceof TransactionInterface
            ) {
                $this->connection->transaction($insertChunks);
            } else {
                $insertChunks();
            }
        } catch (ChannelException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ChannelException::deliveryFailed('database', $e->getMessage());
        }
    }

    /**
     * The INSERT statement up to its VALUES rows, with the table quoted for the connection's SQL dialect.
     */
    private function insertInto(): string
    {
        return 'INSERT INTO ' . $this->connection->quoteIdentifier(self::TABLE)
            . ' (id, type, notifiable_type, notifiable_id, data, read_at, created_at) VALUES ';
    }

    /**
     * Generate a UUID v4 string.
     *
     * @throws RandomException
     */
    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}

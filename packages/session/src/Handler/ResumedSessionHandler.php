<?php

declare(strict_types=1);

namespace Marko\Session\Handler;

use Marko\Session\Contracts\SessionHandlerInterface;
use Override;

/**
 * Wraps the configured handler so a session a request resumed is only ever
 * updated, never created again.
 *
 * With session.use_strict_mode on, every id a request works with either passed
 * validateId() (it exists in the store) or came from create_sid() (it is new).
 * A write() for an id this handler did not create therefore belongs to a
 * resumed session, and goes to update(). When the store no longer holds the
 * session, update() creates nothing and the session is marked lost; PHP still
 * hears that the write succeeded.
 *
 * The handler is registered once per process and lives for a whole worker, so
 * the created ids and the lost mark are dropped on open(), not on close():
 * PHP skips close() when write() throws.
 */
class ResumedSessionHandler implements SessionHandlerInterface
{
    /**
     * Whether a write found the session gone. Stays readable after close();
     * the next open() resets it.
     */
    public private(set) bool $lost = false;

    /**
     * @var array<string, true>
     */
    private array $createdIds = [];

    public function __construct(
        private readonly SessionHandlerInterface $sessionHandler,
    ) {}

    #[Override]
    public function open(
        string $path,
        string $name,
    ): bool {
        $this->lost = false;
        $this->createdIds = [];

        return $this->sessionHandler->open($path, $name);
    }

    #[Override]
    public function close(): bool
    {
        return $this->sessionHandler->close();
    }

    #[Override]
    public function read(
        string $id,
    ): string|false {
        return $this->sessionHandler->read($id);
    }

    #[Override]
    public function write(
        string $id,
        string $data,
    ): bool {
        if (isset($this->createdIds[$id])) {
            return $this->sessionHandler->write($id, $data);
        }

        if (!$this->sessionHandler->update($id, $data)) {
            $this->lost = true;
        }

        return true;
    }

    #[Override]
    public function destroy(
        string $id,
    ): bool {
        return $this->sessionHandler->destroy($id);
    }

    #[Override]
    public function gc(
        int $max_lifetime,
    ): int|false {
        return $this->sessionHandler->gc($max_lifetime);
    }

    #[Override]
    public function validateId(
        string $id,
    ): bool {
        return $this->sessionHandler->validateId($id);
    }

    #[Override]
    public function create_sid(): string
    {
        $id = $this->sessionHandler->create_sid();
        $this->createdIds[$id] = true;

        return $id;
    }

    #[Override]
    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        return $this->sessionHandler->updateTimestamp($id, $data);
    }

    #[Override]
    public function update(
        string $id,
        string $data,
    ): bool {
        return $this->sessionHandler->update($id, $data);
    }
}

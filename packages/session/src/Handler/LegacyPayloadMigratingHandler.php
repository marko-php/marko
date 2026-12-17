<?php

declare(strict_types=1);

namespace Marko\Session\Handler;

use Marko\Session\Contracts\SessionHandlerInterface;
use Override;

/**
 * Wraps the configured handler so sessions stored in the legacy `php`
 * serialize format keep working after the move to `php_serialize`.
 *
 * read() converts a legacy payload on the way in. PHP then compares the
 * encoded $_SESSION with that converted string, and with session.lazy_write it
 * calls updateTimestamp() instead of write() when they match, which would
 * leave the stored payload legacy forever. So for an id this handler
 * converted, updateTimestamp() becomes write().
 *
 * The handler is registered once per process and lives for a whole worker, so
 * the converted ids are dropped after the rewrite, on close() and on destroy().
 */
class LegacyPayloadMigratingHandler implements SessionHandlerInterface
{
    /**
     * @var array<string, true>
     */
    private array $convertedIds = [];

    public function __construct(
        private readonly SessionHandlerInterface $sessionHandler,
        private readonly LegacyPayloadConverter $legacyPayloadConverter,
    ) {}

    #[Override]
    public function open(
        string $path,
        string $name,
    ): bool {
        return $this->sessionHandler->open($path, $name);
    }

    #[Override]
    public function close(): bool
    {
        $this->convertedIds = [];

        return $this->sessionHandler->close();
    }

    #[Override]
    public function read(
        string $id,
    ): string|false {
        $payload = $this->sessionHandler->read($id);

        if ($payload === false) {
            return false;
        }

        $converted = $this->legacyPayloadConverter->convert($payload);

        if ($converted !== $payload) {
            $this->convertedIds[$id] = true;
        }

        return $converted;
    }

    #[Override]
    public function write(
        string $id,
        string $data,
    ): bool {
        unset($this->convertedIds[$id]);

        return $this->sessionHandler->write($id, $data);
    }

    #[Override]
    public function destroy(
        string $id,
    ): bool {
        unset($this->convertedIds[$id]);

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
        return $this->sessionHandler->create_sid();
    }

    #[Override]
    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        if (isset($this->convertedIds[$id])) {
            return $this->write($id, $data);
        }

        return $this->sessionHandler->updateTimestamp($id, $data);
    }

    #[Override]
    public function update(
        string $id,
        string $data,
    ): bool {
        unset($this->convertedIds[$id]);

        return $this->sessionHandler->update($id, $data);
    }
}

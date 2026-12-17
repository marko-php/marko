<?php

declare(strict_types=1);

use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Handler\LegacyPayloadConverter;
use Marko\Session\Handler\LegacyPayloadMigratingHandler;

/**
 * A custom handler of the kind an app writes itself: stores raw bytes and
 * records which write-side method PHP reached.
 */
class LegacyPayloadRecordingHandler implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $stored = [];

    /** @var array<int, string> */
    public array $calls = [];

    public function open(
        string $path,
        string $name,
    ): bool {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(
        string $id,
    ): string|false {
        return $this->stored[$id] ?? '';
    }

    public function write(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'write';
        $this->stored[$id] = $data;

        return true;
    }

    public function destroy(
        string $id,
    ): bool {
        unset($this->stored[$id]);

        return true;
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        return 0;
    }

    public function create_sid(): string
    {
        return str_repeat('a', 40);
    }

    public function validateId(
        string $id,
    ): bool {
        return isset($this->stored[$id]);
    }

    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'updateTimestamp';

        return true;
    }

    public function update(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'update';

        if (!isset($this->stored[$id])) {
            return false;
        }

        $this->stored[$id] = $data;

        return true;
    }
}

function createMigratingHandler(
    LegacyPayloadRecordingHandler $inner,
): LegacyPayloadMigratingHandler {
    return new LegacyPayloadMigratingHandler($inner, new LegacyPayloadConverter());
}

describe('LegacyPayloadMigratingHandler', function (): void {
    it('migrates legacy sessions for a custom handler too', function (): void {
        $inner = new LegacyPayloadRecordingHandler();
        $inner->stored['id1'] = 'user_id|i:42;';
        $handler = createMigratingHandler($inner);

        $payload = $handler->read('id1');
        $handler->updateTimestamp('id1', (string) $payload);

        expect($payload)->toBe(serialize(['user_id' => 42]))
            ->and($inner->calls)->toBe(['write'])
            ->and($inner->stored['id1'])->toBe(serialize(['user_id' => 42]));
    });

    it('forgets converted session ids after close and destroy', function (): void {
        $inner = new LegacyPayloadRecordingHandler();
        $inner->stored['closed'] = 'k|i:1;';
        $inner->stored['destroyed'] = 'k|i:1;';
        $handler = createMigratingHandler($inner);

        $handler->read('closed');
        $handler->close();
        $handler->updateTimestamp('closed', serialize(['k' => 1]));
        $handler->read('destroyed');
        $handler->destroy('destroyed');
        $handler->updateTimestamp('destroyed', serialize(['k' => 1]));

        expect($inner->calls)->toBe(['updateTimestamp', 'updateTimestamp']);
    });

    it('passes update through and forgets the converted id', function (): void {
        $inner = new LegacyPayloadRecordingHandler();
        $inner->stored['id1'] = 'k|i:1;';
        $handler = createMigratingHandler($inner);

        $handler->read('id1');
        $updated = $handler->update('id1', serialize(['k' => 1]));
        $handler->updateTimestamp('id1', serialize(['k' => 1]));

        expect($updated)->toBeTrue()
            ->and($inner->calls)->toBe(['update', 'updateTimestamp'])
            ->and($inner->stored['id1'])->toBe(serialize(['k' => 1]));
    });

    it('rewrites a converted id once, then refreshes the timestamp again', function (): void {
        $inner = new LegacyPayloadRecordingHandler();
        $inner->stored['id1'] = 'k|i:1;';
        $handler = createMigratingHandler($inner);

        $handler->read('id1');
        $handler->updateTimestamp('id1', serialize(['k' => 1]));
        $handler->updateTimestamp('id1', serialize(['k' => 1]));

        expect($inner->calls)->toBe(['write', 'updateTimestamp']);
    });

    it('passes a php_serialize payload through and refreshes only the timestamp', function (): void {
        $inner = new LegacyPayloadRecordingHandler();
        $inner->stored['id1'] = serialize(['k' => 1]);
        $handler = createMigratingHandler($inner);

        $payload = $handler->read('id1');
        $handler->updateTimestamp('id1', (string) $payload);

        expect($payload)->toBe(serialize(['k' => 1]))
            ->and($inner->calls)->toBe(['updateTimestamp']);
    });
});

<?php

declare(strict_types=1);

use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Handler\ResumedSessionHandler;

/**
 * A store that records which write-side method was reached and can be told
 * that its sessions are gone.
 */
class ResumedSessionRecordingHandler implements SessionHandlerInterface
{
    /** @var array<string, string> */
    public array $stored = [];

    /** @var array<int, string> */
    public array $calls = [];

    public function open(
        string $path,
        string $name,
    ): bool {
        $this->calls[] = 'open';

        return true;
    }

    public function close(): bool
    {
        $this->calls[] = 'close';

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
        $this->calls[] = 'destroy';
        unset($this->stored[$id]);

        return true;
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        $this->calls[] = 'gc';

        return 0;
    }

    public function create_sid(): string
    {
        return str_repeat('c', 40);
    }

    public function validateId(
        string $id,
    ): bool {
        $this->calls[] = 'validateId';

        return isset($this->stored[$id]);
    }

    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'updateTimestamp';

        return isset($this->stored[$id]);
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

describe('ResumedSessionHandler', function (): void {
    it('writes a session with a created id through write and a resumed one through update', function (): void {
        $inner = new ResumedSessionRecordingHandler();
        $inner->stored['resumed-id'] = 'old';
        $handler = new ResumedSessionHandler($inner);

        $handler->open('', 'PHPSESSID');
        $createdId = $handler->create_sid();
        $handler->write($createdId, 'new');
        $handler->write('resumed-id', 'changed');

        expect($inner->calls)->toBe(['open', 'write', 'update'])
            ->and($inner->stored[$createdId])->toBe('new')
            ->and($inner->stored['resumed-id'])->toBe('changed');
    });

    it('reports success to PHP and marks the session lost when update finds no session', function (): void {
        $inner = new ResumedSessionRecordingHandler();
        $handler = new ResumedSessionHandler($inner);

        $handler->open('', 'PHPSESSID');
        $reported = $handler->write('destroyed-id', 'data');

        expect($reported)->toBeTrue()
            ->and($handler->lost)->toBeTrue()
            ->and($inner->stored)->toBeEmpty();
    });

    it('forgets created ids and the lost mark on open', function (): void {
        $inner = new ResumedSessionRecordingHandler();
        $handler = new ResumedSessionHandler($inner);
        $handler->open('', 'PHPSESSID');
        $createdId = $handler->create_sid();
        $handler->write('destroyed-id', 'data');

        $handler->open('', 'PHPSESSID');
        $lostAfterOpen = $handler->lost;
        $inner->calls = [];
        $handler->write($createdId, 'data');

        expect($lostAfterOpen)->toBeFalse()
            ->and($inner->calls)->toBe(['update'])
            ->and($inner->stored)->toBeEmpty();
    });
});

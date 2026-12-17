<?php

declare(strict_types=1);

use Marko\Config\ConfigRepository;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Session\Command\GarbageCollectCommand;
use Marko\Session\Config\SessionConfig;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\SessionIdGenerator;

it('collects sessions older than the lifetime in whole seconds when session:gc runs', function (): void {
    $stream = fopen('php://memory', 'w+');
    $handler = new class (new SessionIdGenerator()) implements SessionHandlerInterface
    {
        public ?int $maxLifetime = null;

        public function __construct(
            private readonly SessionIdGenerator $sessionIdGenerator,
        ) {}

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
            return '';
        }

        public function write(
            string $id,
            string $data,
        ): bool {
            return true;
        }

        public function destroy(
            string $id,
        ): bool {
            return true;
        }

        public function gc(
            int $max_lifetime,
        ): int|false {
            $this->maxLifetime = $max_lifetime;

            return 0;
        }

        public function create_sid(): string
        {
            return $this->sessionIdGenerator->generate();
        }

        public function validateId(
            string $id,
        ): bool {
            return true;
        }

        public function updateTimestamp(
            string $id,
            string $data,
        ): bool {
            return true;
        }

        public function update(
            string $id,
            string $data,
        ): bool {
            return true;
        }
    };
    $shipped = require dirname(__DIR__, 3) . '/config/session.php';
    $command = new GarbageCollectCommand($handler, new SessionConfig(new ConfigRepository(['session' => $shipped])));

    $exitCode = $command->execute(new Input([]), new Output($stream));

    expect($exitCode)->toBe(0)
        ->and($handler->maxLifetime)->toBe(7200);
});

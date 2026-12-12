<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Mail\Exceptions\TransportException;
use Time\Duration;

interface SocketInterface
{
    /**
     * A null $timeout means 30 seconds.
     *
     * @throws InvalidDurationException|TransportException
     */
    public function connect(
        string $host,
        int $port,
        ?string $encryption = null,
        ?Duration $timeout = null,
    ): void;

    public function read(): string;

    public function write(string $data): void;

    public function enableTls(): bool;

    public function close(): void;

    public bool $connected {
        get;
    }
}

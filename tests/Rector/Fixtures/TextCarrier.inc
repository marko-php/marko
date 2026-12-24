<?php

declare(strict_types=1);

namespace Marko\Tests\Rector\Fixtures\TextCarrier;

// Not an exception: it only carries the texts of one.
class Unsupported
{
    public function __construct(
        public string $feature,
        public string $driver,
        public string $suggestion,
        public ?string $context = null,
        public ?string $message = null,
    ) {}

    public static function locking(
        string $driver,
    ): self {
        return new self('Locking', $driver, 'Use another driver');
    }
}

$positional = new Unsupported('Locking', 'SQLite', 'Use MySQL', 'While locking');
$mixed = new Unsupported('Locking', 'SQLite', suggestion: 'Use MySQL', message: 'No locking');
$outOfOrder = new Unsupported(suggestion: 'Use MySQL', feature: 'Locking', driver: 'SQLite');
$named = new Unsupported(feature: 'Locking', driver: 'SQLite', suggestion: 'Use MySQL');

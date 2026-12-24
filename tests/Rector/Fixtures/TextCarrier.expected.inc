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
        return new self(feature: 'Locking', driver: $driver, suggestion: 'Use another driver');
    }
}

$positional = new Unsupported(feature: 'Locking', driver: 'SQLite', suggestion: 'Use MySQL', context: 'While locking');
$mixed = new Unsupported(feature: 'Locking', driver: 'SQLite', suggestion: 'Use MySQL', message: 'No locking');
$outOfOrder = new Unsupported(feature: 'Locking', driver: 'SQLite', suggestion: 'Use MySQL');
$named = new Unsupported(feature: 'Locking', driver: 'SQLite', suggestion: 'Use MySQL');

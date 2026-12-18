<?php

declare(strict_types=1);

namespace Marko\PubSub;

use Marko\Config\Attributes\ConfigSection;

#[ConfigSection('pubsub')]
readonly class PubSubConfig
{
    public function __construct(
        public string $driver,
        public string $prefix,
    ) {}
}

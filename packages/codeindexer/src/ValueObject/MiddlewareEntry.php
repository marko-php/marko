<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\ValueObject;

readonly class MiddlewareEntry
{
    public function __construct(
        public string $class,
        public string $module,
    ) {}
}

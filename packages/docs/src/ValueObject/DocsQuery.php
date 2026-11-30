<?php

declare(strict_types=1);

namespace Marko\Docs\ValueObject;

readonly class DocsQuery
{
    public const int MIN_LIMIT = 1;

    public const int MAX_LIMIT = 50;

    public function __construct(
        public string $query,
        public int $limit = 10,
    ) {}
}

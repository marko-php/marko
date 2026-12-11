<?php

declare(strict_types=1);

namespace Marko\Debugbar\Data;

readonly class ViewRenderRecord
{
    /**
     * @param list<string> $dataKeys
     */
    public function __construct(
        public string $method,
        public string $template,
        public array $dataKeys,
        public float $start,
        public float $durationMs,
        public int $outputSize,
    ) {}
}

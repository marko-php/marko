<?php

declare(strict_types=1);

namespace Marko\Debugbar\Collectors;

use Marko\Debugbar\Data\QueryRecord;
use Marko\Debugbar\Debugbar;
use Marko\Debugbar\Support\Redactor;

class DatabaseCollector implements CollectorInterface
{
    public function __construct(
        private readonly Redactor $redactor = new Redactor(),
    ) {}

    public function name(): string
    {
        return 'database';
    }

    public function collect(
        Debugbar $debugbar,
    ): array {
        $queries = $debugbar->queries();
        $duration = array_reduce(
            $queries,
            static fn (float $total, QueryRecord $query): float => $total + $query->durationMs,
            0.0,
        );
        $withBindings = $debugbar->configBool('debugbar.options.database.with_bindings', false);

        return [
            'label' => 'Database',
            'badge' => count($queries),
            'count' => count($queries),
            'duration_ms' => round($duration, 2),
            'slow_threshold_ms' => $debugbar->configFloat('debugbar.options.database.slow_threshold_ms', 100.0),
            'queries' => array_map(
                fn (QueryRecord $query): array => $this->maskBindings(
                    $query->toArray($debugbar->startTime(), $withBindings),
                ),
                $queries,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function maskBindings(
        array $query,
    ): array {
        $query['bindings'] = $this->redactor->bindings($query['bindings']);

        return $query;
    }
}

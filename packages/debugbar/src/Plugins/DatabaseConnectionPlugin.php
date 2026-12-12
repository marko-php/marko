<?php

declare(strict_types=1);

namespace Marko\Debugbar\Plugins;

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Debugbar\Debugbar;

#[Plugin(target: ConnectionInterface::class)]
class DatabaseConnectionPlugin
{
    /**
     * @var array<string, list<float>>
     */
    private array $started = [];

    public function __construct(
        private readonly Debugbar $debugbar,
    ) {}

    /**
     * @param array<mixed> $bindings
     */
    #[Before(method: 'query')]
    public function beforeQuery(
        string $sql,
        array $bindings = [],
    ): void {
        $this->start('query', $sql);
    }

    /**
     * @param array<array<string, mixed>> $result
     * @param array<mixed> $bindings
     * @return array<array<string, mixed>>
     */
    #[After(method: 'query')]
    public function afterQuery(
        array $result,
        string $sql,
        array $bindings = [],
    ): array {
        $this->finish('query', $sql, $bindings, count($result));

        return $result;
    }

    /**
     * @param array<mixed> $bindings
     */
    #[Before(method: 'execute')]
    public function beforeExecute(
        string $sql,
        array $bindings = [],
    ): void {
        $this->start('execute', $sql);
    }

    /**
     * @param array<mixed> $bindings
     */
    #[After(method: 'execute')]
    public function afterExecute(
        int $result,
        string $sql,
        array $bindings = [],
    ): int {
        $this->finish('execute', $sql, $bindings, $result);

        return $result;
    }

    private function start(
        string $type,
        string $sql,
    ): void {
        if (
            ! $this->debugbar->isEnabled()
            || $this->isNested($type, $sql)
        ) {
            return;
        }

        $this->started[$this->key($type, $sql)][] = microtime(true);
    }

    /**
     * @param array<mixed> $bindings
     */
    private function finish(
        string $type,
        string $sql,
        array $bindings,
        int $rows,
    ): void {
        if (
            ! $this->debugbar->isEnabled()
            || $this->isNested($type, $sql)
        ) {
            return;
        }

        $key = $this->key($type, $sql);
        $start = array_pop($this->started[$key]);

        if (! is_float($start)) {
            return;
        }

        $this->debugbar->recordQuery(
            type: $type,
            sql: $sql,
            bindings: $bindings,
            start: $start,
            durationMs: round((microtime(true) - $start) * 1000, 2),
            rows: $rows,
        );
    }

    /**
     * True when this call is the inner one of a connection passing the same statement to another
     * connection, such as a read/write connection to a node: only the outer call is recorded.
     * The call stack decides, not the start times left in $started: a call that threw runs no
     * after hook, so a leftover start time does not mean a call is still running.
     */
    private function isNested(
        string $type,
        string $sql,
    ): bool {
        $interceptors = [];

        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
            $object = $frame['object'] ?? null;

            if (
                $object instanceof PluginInterceptedInterface
                && $object instanceof ConnectionInterface
                && $frame['function'] === $type
                && ($frame['args'][0] ?? null) === $sql
            ) {
                $interceptors[spl_object_id($object)] = true;
            }
        }

        return count($interceptors) > 1;
    }

    private function key(
        string $type,
        string $sql,
    ): string {
        return $type.':'.md5($sql);
    }
}

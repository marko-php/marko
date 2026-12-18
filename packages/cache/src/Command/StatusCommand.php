<?php

declare(strict_types=1);

namespace Marko\Cache\Command;

use Marko\Cache\Config\CacheConfig;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Module\DriverInspector;

/** @noinspection PhpUnused */
#[Command(name: 'cache:status', description: 'Show cache statistics')]
readonly class StatusCommand implements CommandInterface
{
    private const string FILE_DRIVER_CLASS = 'Marko\Cache\File\Driver\FileCacheDriver';

    public function __construct(
        private CacheConfig $config,
        private CacheInterface $cache,
        private DriverInspector $driverInspector,
    ) {}

    public function execute(
        Input $input,
        Output $output,
    ): int {
        $driver = $this->driverInspector->inspect($this->cache);

        $output->writeLine("Cache Driver: {$driver->label()}");

        // marko/cache must not depend on marko/cache-file, so the class is named by string.
        if (!is_a($driver->class, self::FILE_DRIVER_CLASS, true)) {
            return 0;
        }

        $path = $this->config->path();

        $output->writeLine("Cache Path: $path");

        if (is_dir($path)) {
            $stats = $this->getFileStats($path);
            $output->writeLine("Items: {$stats['count']}");
            $output->writeLine("Total Size: {$stats['size']}");
        }

        return 0;
    }

    /**
     * @return array{count: int, size: string}
     */
    private function getFileStats(
        string $path,
    ): array {
        $files = glob($path . '/*.cache');
        $count = $files !== false ? count($files) : 0;
        $totalSize = 0;

        if ($files !== false) {
            foreach ($files as $file) {
                $size = filesize($file);
                $totalSize += $size !== false ? $size : 0;
            }
        }

        return [
            'count' => $count,
            'size' => $this->formatBytes($totalSize),
        ];
    }

    private function formatBytes(
        int $bytes,
    ): string {
        if ($bytes < 1024) {
            return "$bytes B";
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return round($bytes / (1024 * 1024), 1) . ' MB';
    }
}

<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools\Runtime;

use Marko\Mcp\Tools\ToolDefinition;
use Marko\Mcp\Tools\ToolHandlerInterface;
use Marko\Mcp\Upgrade\InstalledMarko;
use PDO;

readonly class AppInfoTool implements ToolHandlerInterface
{
    public function __construct(
        private InstalledMarko $installedMarko,
    ) {}

    public static function definition(
        InstalledMarko $installedMarko,
    ): ToolDefinition {
        return new ToolDefinition(
            name: 'app_info',
            description: 'Return PHP version, Marko version, DB engine, and installed marko/* package versions',
            inputSchema: ['type' => 'object', 'properties' => []],
            handler: new self($installedMarko),
        );
    }

    public function handle(
        array $arguments,
    ): array {
        $lines = [];
        $lines[] = 'PHP version: ' . PHP_VERSION;
        $lines[] = 'Marko version: ' . ($this->installedMarko->version() ?? 'unknown');

        $dbEngine = $this->resolveDbEngine();

        if ($dbEngine !== null) {
            $lines[] = 'DB engine: ' . $dbEngine;
        }

        $packages = $this->installedMarko->packages();

        if ($packages !== []) {
            $lines[] = '';
            $lines[] = 'Installed marko/* packages:';

            foreach ($packages as $name => $version) {
                $lines[] = "  $name: $version";
            }
        }

        return ['content' => [['type' => 'text', 'text' => implode("\n", $lines)]]];
    }

    private function resolveDbEngine(): ?string
    {
        if (! extension_loaded('pdo')) {
            return null;
        }

        $drivers = PDO::getAvailableDrivers();

        return $drivers !== [] ? implode(', ', $drivers) : null;
    }
}

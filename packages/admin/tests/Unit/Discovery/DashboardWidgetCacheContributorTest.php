<?php

declare(strict_types=1);

namespace Marko\Admin\Tests\Unit\Discovery\DashboardWidgetCacheContributor;

use Marko\Admin\Discovery\DashboardWidgetCacheContributor;
use Marko\Admin\Discovery\DashboardWidgetDefinition;
use Marko\Admin\Discovery\DashboardWidgetDiscovery;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Module\ModuleManifest;

/**
 * A module whose src/ declares one widget.
 */
function widgetCacheTestModule(): ModuleManifest
{
    $tempDir = sys_get_temp_dir() . '/marko-admin-widget-cache-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/src', 0755, true);
    file_put_contents($tempDir . '/src/StockWidget.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace DashboardWidgetCacheTest;

use Marko\Admin\Attributes\DashboardWidget;
use Marko\Admin\Contracts\DashboardWidgetInterface;

#[DashboardWidget(id: 'stock', label: 'Stock', permission: 'warehouse.stock.view', sortOrder: 40)]
class StockWidget implements DashboardWidgetInterface
{
    public function render(): string { return ''; }
}
PHP);

    return new ModuleManifest(
        name: 'test/stock',
        version: '1.0.0',
        path: $tempDir,
    );
}

function removeWidgetCacheTestModule(
    ModuleManifest $module,
): void {
    unlink($module->path . '/src/StockWidget.php');
    rmdir($module->path . '/src');
    rmdir($module->path);
}

describe('DashboardWidgetCacheContributor', function (): void {
    it('compiles every widget definition into exportable records and hydrates equal definitions', function (): void {
        $module = widgetCacheTestModule();
        $discovery = new DashboardWidgetDiscovery();
        $contributor = new DashboardWidgetCacheContributor($discovery);

        try {
            $live = $discovery->discoverAll([$module]);
            $section = $contributor->compile([$module]);
        } finally {
            removeWidgetCacheTestModule($module);
        }

        $hydrated = $contributor->hydrate($section);

        expect($contributor->key())->toBe('dashboard_widgets')
            ->and($section)->toBe([
                [
                    'className' => 'DashboardWidgetCacheTest\\StockWidget',
                    'id' => 'stock',
                    'label' => 'Stock',
                    'permission' => 'warehouse.stock.view',
                    'sortOrder' => 40,
                ],
            ])
            ->and($hydrated)->toEqual($live)
            ->and($hydrated[0])->toBeInstanceOf(DashboardWidgetDefinition::class);
    });

    it(
        'throws a malformed section error for an invalid cached widget record',
        function (array $section, string $problem): void {
            $contributor = new DashboardWidgetCacheContributor(new DashboardWidgetDiscovery());

            expect(fn () => $contributor->hydrate($section))
                ->toThrow(DiscoveryCacheException::class, $problem);
        },
    )->with([
        'record is not an array' => [['stock'], 'dashboard widget 0 must be an array'],
        'missing class name' => [
            [['id' => 'a', 'label' => 'A', 'permission' => '', 'sortOrder' => 0]],
            'dashboard widget 0.className must be a string',
        ],
        'permission is not a string' => [
            [['className' => 'A', 'id' => 'a', 'label' => 'A', 'permission' => 5, 'sortOrder' => 0]],
            'dashboard widget 0.permission must be a string',
        ],
        'sort order is not an int' => [
            [['className' => 'A', 'id' => 'a', 'label' => 'A', 'permission' => '', 'sortOrder' => '1']],
            'dashboard widget 0.sortOrder must be an int',
        ],
    ]);
});

<?php

declare(strict_types=1);

namespace Marko\Admin\Tests\Unit\Discovery\DashboardWidgetDiscovery;

use Marko\Admin\Discovery\DashboardWidgetDiscovery;
use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Module\ModuleManifest;

/**
 * Write PHP files into a fresh module's src/ and return its manifest.
 *
 * @param array<string, string> $files file name => code
 */
function widgetDiscoveryModule(
    array $files,
): ModuleManifest {
    $path = sys_get_temp_dir() . '/marko-admin-widget-discovery-' . bin2hex(random_bytes(8));
    mkdir($path . '/src', 0755, true);

    foreach ($files as $fileName => $code) {
        file_put_contents("$path/src/$fileName", $code);
    }

    return new ModuleManifest(
        name: 'test/widgets-' . basename($path),
        version: '1.0.0',
        path: $path,
    );
}

function removeWidgetDiscoveryModule(
    ModuleManifest $module,
): void {
    array_map('unlink', glob($module->path . '/src/*.php') ?: []);
    rmdir($module->path . '/src');
    rmdir($module->path);
}

/**
 * A widget class in the given namespace.
 */
function widgetDiscoveryCode(
    string $namespace,
    string $class,
    string $id,
): string {
    return <<<PHP
<?php

declare(strict_types=1);

namespace $namespace;

use Marko\\Admin\\Attributes\\DashboardWidget;
use Marko\\Admin\\Contracts\\DashboardWidgetInterface;

#[DashboardWidget(id: '$id', label: '$class')]
class $class implements DashboardWidgetInterface
{
    public function render(): string { return ''; }
}
PHP;
}

it('throws when two widgets share an id', function (): void {
    $first = widgetDiscoveryModule([
        'FirstWidget.php' => widgetDiscoveryCode('DashboardWidgetDiscoveryDuplicate\\One', 'FirstWidget', 'revenue'),
    ]);
    $second = widgetDiscoveryModule([
        'SecondWidget.php' => widgetDiscoveryCode('DashboardWidgetDiscoveryDuplicate\\Two', 'SecondWidget', 'revenue'),
    ]);

    try {
        expect(fn () => new DashboardWidgetDiscovery()->discoverAll([$first, $second]))->toThrow(
            AdminException::class,
            "Dashboard widget with id 'revenue' is declared by both "
            . "'DashboardWidgetDiscoveryDuplicate\\One\\FirstWidget' and 'DashboardWidgetDiscoveryDuplicate\\Two\\SecondWidget'",
        );
    } finally {
        removeWidgetDiscoveryModule($first);
        removeWidgetDiscoveryModule($second);
    }
});

it('throws when a class with the attribute does not implement the interface', function (): void {
    $module = widgetDiscoveryModule([
        'PlainWidget.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace DashboardWidgetDiscoveryPlain;

use Marko\Admin\Attributes\DashboardWidget;

#[DashboardWidget(id: 'plain', label: 'Plain')]
class PlainWidget
{
}
PHP,
    ]);

    try {
        expect(fn () => new DashboardWidgetDiscovery()->discoverAll([$module]))->toThrow(
            AdminException::class,
            "Class 'DashboardWidgetDiscoveryPlain\\PlainWidget' has #[DashboardWidget] attribute "
            . 'but does not implement DashboardWidgetInterface',
        );
    } finally {
        removeWidgetDiscoveryModule($module);
    }
});

it('throws when a class without the attribute is parsed as a widget', function (): void {
    expect(fn () => new DashboardWidgetDiscovery()->parseDashboardWidgetClass(AdminException::class))->toThrow(
        AdminException::class,
        "Class 'Marko\\Admin\\Exceptions\\AdminException' is not marked with #[DashboardWidget]",
    );
});

it('skips a file that only mentions the DashboardWidget attribute', function (): void {
    $module = widgetDiscoveryModule([
        'Mention.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace DashboardWidgetDiscoveryMention;

// Add #[DashboardWidget(id: 'x', label: 'X')] to a class to show it on the dashboard.
class Mention
{
}
PHP,
        'Unrelated.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace DashboardWidgetDiscoveryMention;

class Unrelated
{
}
PHP,
        'Longer.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace DashboardWidgetDiscoveryMention;

use Attribute;

#[Attribute]
class DashboardWidgetFilter
{
}
PHP,
        'Real.php' => widgetDiscoveryCode('DashboardWidgetDiscoveryMention', 'Real', 'real'),
    ]);

    try {
        $classes = new DashboardWidgetDiscovery()->discoverInModule($module);
    } finally {
        removeWidgetDiscoveryModule($module);
    }

    expect($classes)->toBe(['DashboardWidgetDiscoveryMention\\Real'])
        ->and(class_exists('DashboardWidgetDiscoveryMention\\Unrelated', false))->toBeFalse();
});

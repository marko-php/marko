<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Discovery\DiscoveryCache;
use Marko\Core\Discovery\DiscoveryCompiler;

/*
 * A temporary project for the plugin order tests: a store whose OrderService::place() is extended by the
 * FraudCheck, GiftNote, Loyalty and ReserveStock plugins of modules in vendor/, modules/ and app/.
 * In every source, {ns} stands for the project's unique namespace.
 */

/**
 * @param array<string, array{module?: string, classes?: array<string, string>, suggest?: string}> $modules
 *        Keyed by the module directory, such as 'vendor/acme/checkout' or 'app/store'
 * @return array{base: string, ns: string}
 */
function pluginOrderProject(
    array $modules,
): array {
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-plugin-order-$id";
    $ns = "PluginOrder$id";

    foreach (['vendor', 'modules', 'app'] as $dir) {
        mkdir("$base/$dir", 0755, true);
    }

    foreach ($modules as $dir => $module) {
        $path = "$base/$dir";
        mkdir("$path/src", 0755, true);

        file_put_contents("$path/composer.json", json_encode([
            'name' => pluginOrderModuleName($dir),
            'autoload' => ['psr-4' => ["$ns\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
            'suggest' => isset($module['suggest']) ? [$module['suggest'] => 'Optional'] : (object) [],
        ]));
        file_put_contents(
            "$path/module.php",
            "<?php\n\ndeclare(strict_types=1);\n\nreturn "
                . str_replace('{ns}', $ns, $module['module'] ?? '[]') . ";\n",
        );

        foreach ($module['classes'] ?? [] as $class => $source) {
            $file = "$path/src/$class.php";
            file_put_contents(
                $file,
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace $ns;\n\n" . str_replace('{ns}', $ns, $source) . "\n",
            );

            if (str_starts_with($dir, 'vendor/')) {
                // Nothing autoloads the temporary vendor/
                require_once $file;
            }
        }
    }

    return ['base' => $base, 'ns' => $ns];
}

/**
 * The store: OrderService with the ReserveStock plugin in one vendor module, GiftNote in another, Loyalty
 * in modules/ and FraudCheck in app/. Without a list they run stock, gift, loyalty, fraud.
 *
 * @param array<string, string> $moduleSources module.php sources by module directory
 * @return array{base: string, ns: string}
 */
function pluginOrderStore(
    array $moduleSources = [],
): array {
    $classes = [
        'vendor/acme/checkout' => [
            'OrderService' => pluginOrderService(),
            'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
            // A second target with one plugin, for a target whose only plugin is off
            'InvoiceService' => pluginOrderService('InvoiceService'),
            'TaxStampPlugin' => pluginOrderPlugin('TaxStampPlugin', 'tax', 'InvoiceService'),
        ],
        'vendor/acme/gifting' => ['GiftNotePlugin' => pluginOrderPlugin('GiftNotePlugin', 'gift')],
        'modules/loyalty' => ['LoyaltyPlugin' => pluginOrderPlugin('LoyaltyPlugin', 'loyalty')],
        'app/store' => ['FraudCheckPlugin' => pluginOrderPlugin('FraudCheckPlugin', 'fraud')],
    ];
    $modules = [];

    foreach ($classes as $dir => $ofModule) {
        $modules[$dir] = ['module' => $moduleSources[$dir] ?? '[]', 'classes' => $ofModule];
    }

    return pluginOrderProject($modules);
}

/**
 * Replace the module.php of a module in an already built project.
 *
 * @param array{base: string, ns: string} $project
 */
function pluginOrderModulePhp(
    array $project,
    string $dir,
    string $source,
): void {
    file_put_contents(
        "{$project['base']}/$dir/module.php",
        "<?php\n\nreturn " . str_replace('{ns}', $project['ns'], $source) . ";\n",
    );
}

/**
 * A catalog: ProductRepository implements ProductStorage and SearchIndex. The AuditSave and LogSave plugins
 * target ProductStorage, CleanName targets SearchIndex and Stamp targets the class. Without a list they run
 * audit, log, clean, stamp.
 *
 * @param array<string, string> $moduleSources module.php sources by module directory
 * @return array{base: string, ns: string}
 */
function pluginOrderCatalog(
    array $moduleSources = [],
): array {
    $interface = fn (string $name): string => "interface $name\n{\n"
        . "    public function save(string \$trail = ''): string;\n}";
    $classes = [
        'vendor/acme/catalog' => [
            'ProductStorage' => $interface('ProductStorage'),
            'SearchIndex' => $interface('SearchIndex'),
            'ProductRepository' => "class ProductRepository implements ProductStorage, SearchIndex\n{\n"
                . "    public function save(string \$trail = ''): string\n    {\n"
                . "        return 'saved' . \$trail;\n    }\n}",
            'AuditSavePlugin' => pluginOrderPlugin('AuditSavePlugin', 'audit', 'ProductStorage', 'save'),
            'CleanNamePlugin' => pluginOrderPlugin('CleanNamePlugin', 'clean', 'SearchIndex', 'save'),
            'LogSavePlugin' => pluginOrderPlugin('LogSavePlugin', 'log', 'ProductStorage', 'save'),
            'StampPlugin' => pluginOrderPlugin('StampPlugin', 'stamp', 'ProductRepository', 'save'),
        ],
        'app/store' => [],
    ];
    $modules = [];

    foreach ($classes as $dir => $ofModule) {
        $modules[$dir] = ['module' => $moduleSources[$dir] ?? '[]', 'classes' => $ofModule];
    }

    return pluginOrderProject($modules);
}

/**
 * A BaseRepository and a ChildRepository of it, for a closure binding. FirstBase and SecondBase target the
 * base class and Child targets the child. Without a list they run first, second, child.
 *
 * @return array{base: string, ns: string}
 */
function pluginOrderFamily(
    string $moduleSource,
): array {
    return pluginOrderProject([
        'vendor/acme/catalog' => ['classes' => [
            'BaseRepository' => "class BaseRepository\n{\n"
                . "    public function save(string \$trail = ''): string\n    {\n"
                . "        return 'saved' . \$trail;\n    }\n}",
            'ChildRepository' => 'class ChildRepository extends BaseRepository {}',
            'FirstBasePlugin' => pluginOrderPlugin('FirstBasePlugin', 'first', 'BaseRepository', 'save'),
            'SecondBasePlugin' => pluginOrderPlugin('SecondBasePlugin', 'second', 'BaseRepository', 'save'),
            'ChildPlugin' => pluginOrderPlugin('ChildPlugin', 'child', 'ChildRepository', 'save'),
        ]],
        'app/store' => ['module' => $moduleSource],
    ]);
}

/**
 * A module.php with one before list. Entries are short class names of the project, or OtherPlugins.
 *
 * @param array<string> $entries
 */
function pluginOrderList(
    array $entries,
    string $class = 'OrderService',
    string $method = 'place',
): string {
    $classes = implode(', ', array_map(
        fn (string $entry): string => $entry === 'OtherPlugins'
            ? '\\Marko\\Core\\Plugin\\OtherPlugins::class'
            : "\\{ns}\\$entry::class",
        $entries,
    ));

    return "['plugins' => [\\{ns}\\$class::class => ['$method' => ['before' => [$classes]]]]]";
}

/**
 * The composer name of the module in a directory: 'vendor/acme/checkout' is acme/checkout, 'app/store' is
 * app/store.
 */
function pluginOrderModuleName(
    string $dir,
): string {
    return str_starts_with($dir, 'vendor/') ? substr($dir, strlen('vendor/')) : $dir;
}

/**
 * The target: place() returns 'placed', followed by what the before plugins appended to the argument.
 */
function pluginOrderService(
    string $class = 'OrderService',
): string {
    return "class $class\n{\n    public function place(string \$trail = ''): string\n    {\n"
        . "        return 'placed' . \$trail;\n    }\n}";
}

/**
 * A plugin that appends its token before the target method runs, so the result shows the run order.
 */
function pluginOrderPlugin(
    string $class,
    string $token,
    string $target = 'OrderService',
    string $method = 'place',
): string {
    return "use Marko\\Core\\Attributes\\Before;\nuse Marko\\Core\\Attributes\\Plugin;\n\n"
        . "#[Plugin(target: $target::class)]\nclass $class\n{\n"
        . "    #[Before]\n    public function $method(string \$trail): array\n    {\n"
        . "        return [\$trail . ' $token'];\n    }\n}";
}

/**
 * Boot a live app on the project. A failed boot leaves the bootstrap error handler installed.
 */
function pluginOrderBoot(
    string $base,
): Application {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");

    try {
        $app->initialize(false);
    } finally {
        $app->bootstrapErrorHandler->unregister();
    }

    return $app;
}

/**
 * Write the discovery cache from a live boot, as discovery:cache does. marko/routing is autoloadable in this
 * monorepo but not installed as a module here, so its 'routes' and 'http_exception_responders' sections are
 * added by hand.
 *
 * @param (Closure(array<string, mixed>): array<string, mixed>)|null $change Changes the payload before it is written
 */
function pluginOrderCompile(
    Application $live,
    ?Closure $change = null,
): void {
    $payload = new DiscoveryCompiler($live->container)->compile($live->modules);
    $payload['sections']['routes'] = [];
    $payload['sections']['http_exception_responders'] = [];
    $live->container->get(DiscoveryCache::class)->write($change === null ? $payload : $change($payload));
}

/**
 * Boot an app on the project from its discovery cache.
 */
function pluginOrderCachedBoot(
    string $base,
): Application {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");

    try {
        $app->initialize();
    } finally {
        $app->bootstrapErrorHandler->unregister();
    }

    return $app;
}

function pluginOrderCleanup(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        // A link to a directory counts as a directory, and only unlink() removes it
        if (
            $item->isDir()
            && !$item->isLink()
        ) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }

    rmdir($dir);
}

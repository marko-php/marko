<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Container\Container;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Core\Plugin\PluginArrangement;
use PHPUnit\Framework\Assert;

require_once __DIR__ . '/PluginOrderProject.php';

/**
 * A project whose app plugin has the given #[Before] attribute, in a file without strict_types, where PHP
 * turns a number into a string instead of raising an error.
 *
 * @return array{base: string, ns: string}
 */
function pluginOrderLooseProject(
    string $attribute,
    string $moduleSource = '[]',
): array {
    $project = pluginOrderProject([
        'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
        'app/store' => ['module' => $moduleSource, 'classes' => []],
    ]);
    $source = str_replace('#[Before]', $attribute, pluginOrderPlugin('ReserveStockPlugin', 'stock'));
    file_put_contents(
        "{$project['base']}/app/store/src/ReserveStockPlugin.php",
        "<?php\n\nnamespace {$project['ns']};\n\n$source\n",
    );

    return $project;
}

/**
 * What discovery:cache does with the modules of the project.
 *
 * @return array<string, mixed>
 */
function pluginOrderCompileModules(
    string $base,
): array {
    $discovery = new ModuleDiscovery(new ManifestParser());

    return new DiscoveryCompiler(new Container())->compile([
        ...$discovery->discoverInVendor("$base/vendor"),
        ...$discovery->discoverInApp("$base/app"),
    ]);
}

describe('Plugin order on a live boot', function (): void {
    beforeEach(function (): void {
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            pluginOrderCleanup($this->base);
        }
    });

    it('runs the plugins of two interfaces in the order of a list on the class', function (): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(
                ['LogSavePlugin', 'CleanNamePlugin', 'OtherPlugins'],
                'ProductRepository',
                'save',
            ),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved log clean audit stamp');
    });

    it('runs a class plugin before an interface plugin when a list on the class says so', function (): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(['StampPlugin', 'OtherPlugins'], 'ProductRepository', 'save'),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved stamp audit log clean');
    });

    it('runs plugins the list does not name at the marker, in the default order', function (): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(
                ['CleanNamePlugin', 'OtherPlugins', 'AuditSavePlugin'],
                'ProductRepository',
                'save',
            ),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved clean log stamp audit');
    });

    it('uses the list of the interface for a class without a list', function (): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(['LogSavePlugin', 'OtherPlugins'], 'ProductStorage', 'save'),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved log audit clean stamp');
    });

    it('uses the list on the class instead of the list on its interface', function (): void {
        $project = pluginOrderCatalog([
            'vendor/acme/catalog' => pluginOrderList(['LogSavePlugin', 'OtherPlugins'], 'ProductStorage', 'save'),
            'app/store' => pluginOrderList(
                ['CleanNamePlugin', 'AuditSavePlugin', 'LogSavePlugin', 'OtherPlugins'],
                'ProductRepository',
                'save',
            ),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())
            ->toBe('saved clean audit log stamp');
    });

    it('orders the plugins of a final class that has a list and only interface plugins', function (): void {
        $interface = "interface Storage\n{\n    public function save(string \$trail = ''): string;\n}";
        $project = pluginOrderProject([
            'vendor/acme/catalog' => ['classes' => [
                'Storage' => $interface,
                'FinalRepository' => "final class FinalRepository implements Storage\n{\n"
                    . "    public function save(string \$trail = ''): string\n    {\n"
                    . "        return 'saved' . \$trail;\n    }\n}",
                'AuditPlugin' => pluginOrderPlugin('AuditPlugin', 'audit', 'Storage', 'save'),
                'LogPlugin' => pluginOrderPlugin('LogPlugin', 'log', 'Storage', 'save'),
            ]],
            'app/store' => [
                'module' => pluginOrderList(['LogPlugin', 'OtherPlugins'], 'FinalRepository', 'save'),
            ],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);
        $app->container->bind($project['ns'] . '\\Storage', $project['ns'] . '\\FinalRepository');

        expect($app->container->get($project['ns'] . '\\Storage')->save())->toBe('saved log audit');
    });

    it('runs the plugins of the returned object at the marker of a list on the bound class', function (): void {
        $project = pluginOrderFamily(
            pluginOrderList(['SecondBasePlugin', 'OtherPlugins', 'FirstBasePlugin'], 'BaseRepository', 'save'),
        );
        $this->base = $project['base'];
        $child = $project['ns'] . '\\ChildRepository';

        $app = pluginOrderBoot($project['base']);
        $app->container->bind($project['ns'] . '\\BaseRepository', fn (): object => new $child());

        expect($app->container->get($project['ns'] . '\\BaseRepository')->save())
            ->toBe('saved second child first');
    });

    it('takes the list of the real class when the bound class has a list too', function (): void {
        $project = pluginOrderFamily(
            "['plugins' => ["
            . "\\{ns}\\BaseRepository::class => ['save' => ['before' => ["
            . '\\{ns}\\SecondBasePlugin::class, \\Marko\\Core\\Plugin\\OtherPlugins::class]]], '
            . "\\{ns}\\ChildRepository::class => ['save' => ['before' => ["
            . '\\{ns}\\ChildPlugin::class, \\Marko\\Core\\Plugin\\OtherPlugins::class]]]]]',
        );
        $this->base = $project['base'];
        $child = $project['ns'] . '\\ChildRepository';

        $app = pluginOrderBoot($project['base']);
        $app->container->bind($project['ns'] . '\\BaseRepository', fn (): object => new $child());

        // The plugins of the bound class that the list on the real class does not name run at its marker, in
        // the order their own list gives them
        expect($app->container->get($project['ns'] . '\\BaseRepository')->save())
            ->toBe('saved child second first');
    });

    it('matches the method of a class list and of an interface plugin without case', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/catalog' => ['classes' => [
                'Storage' => "interface Storage\n{\n    public function Save(string \$trail = ''): string;\n}",
                'Repository' => "class Repository implements Storage\n{\n"
                    . "    public function save(string \$trail = ''): string\n    {\n"
                    . "        return 'saved' . \$trail;\n    }\n}",
                'AuditPlugin' => pluginOrderPlugin('AuditPlugin', 'audit', 'Storage', 'Save'),
                'LogPlugin' => pluginOrderPlugin('LogPlugin', 'log', 'Storage', 'Save'),
            ]],
            'app/store' => ['module' => pluginOrderList(['LogPlugin', 'OtherPlugins'], 'Repository', 'save')],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);
        $app->container->bind($project['ns'] . '\\Storage', $project['ns'] . '\\Repository');

        // The wrapper calls the method as the interface spells it, the subclass as the class does
        expect($app->container->get($project['ns'] . '\\Storage')->Save())->toBe('saved log audit')
            ->and($app->container->get($project['ns'] . '\\Repository')->save())->toBe('saved log audit');
    });

    it('uses the list of a replaced class that has no plugin for an object of that class', function (
        string $listed,
    ): void {
        $project = pluginOrderCatalog([
            'app/store' => pluginOrderList(['LogSavePlugin', 'OtherPlugins'], $listed, 'save'),
        ]);
        $this->base = $project['base'];
        file_put_contents(
            "{$project['base']}/app/store/src/OwnRepository.php",
            "<?php\n\nnamespace {$project['ns']};\n\nuse Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: ProductRepository::class)]\nclass OwnRepository extends ProductRepository {}\n",
        );
        // StampPlugin is the only plugin of the class itself, so without it the class has only the list
        pluginOrderModulePhp(
            $project,
            'vendor/acme/catalog',
            "['disabledPlugins' => [\\{ns}\\StampPlugin::class]]",
        );
        $base = $project['ns'] . '\\ProductRepository';

        $app = pluginOrderBoot($project['base']);
        $app->container->bind($project['ns'] . '\\SearchIndex', fn (): object => new $base());

        expect($app->container->get($project['ns'] . '\\SearchIndex')->save())->toBe('saved log audit clean');
    })->with([
        'a list under the replaced class' => 'ProductRepository',
        'a list under the replacement' => 'OwnRepository',
    ]);

    it('keeps a plugin off that a class list names when it is off for its interface', function (): void {
        $project = pluginOrderCatalog([
            'vendor/acme/catalog' => "['disabledPlugins' => [\\{ns}\\LogSavePlugin::class]]",
            'app/store' => pluginOrderList(['LogSavePlugin', 'OtherPlugins'], 'ProductRepository', 'save'),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\ProductRepository')->save())->toBe('saved audit clean stamp');
    });

    it('orders the after plugins of two interfaces by default and by a list on the class', function (
        string $moduleSource,
        string $expected,
    ): void {
        $plugin = fn (string $class, string $token, string $target): string => "use Marko\\Core\\Attributes\\After;\n"
            . "use Marko\\Core\\Attributes\\Plugin;\n\n#[Plugin(target: $target::class)]\nclass $class\n{\n"
            . "    #[After]\n    public function save(string \$result): string\n    {\n"
            . "        return \$result . ' $token';\n    }\n}";
        $interface = fn (string $name): string => "interface $name\n{\n    public function save(): string;\n}";
        $project = pluginOrderProject([
            'vendor/acme/catalog' => ['classes' => [
                'Storage' => $interface('Storage'),
                'Index' => $interface('Index'),
                'Repository' => "class Repository implements Storage, Index\n{\n"
                    . "    public function save(): string\n    {\n        return 'saved';\n    }\n}",
                'AuditPlugin' => $plugin('AuditPlugin', 'audit', 'Storage'),
                'CleanPlugin' => $plugin('CleanPlugin', 'clean', 'Index'),
                'LogPlugin' => $plugin('LogPlugin', 'log', 'Storage'),
            ]],
            'app/store' => ['module' => $moduleSource],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\Repository')->save())->toBe($expected);
    })->with([
        'without a list' => ['[]', 'saved audit log clean'],
        'with a list on the class' => [
            "['plugins' => [\\{ns}\\Repository::class => ['save' => ['after' => ["
            . '\\{ns}\\CleanPlugin::class, \\Marko\\Core\\Plugin\\OtherPlugins::class, \\{ns}\\AuditPlugin::class'
            . ']]]]]',
            'saved clean log audit',
        ],
    ]);

    it('boots with two default plugins on one method and runs vendor before app', function (): void {
        $project = pluginOrderProject([
            // Loads after the app module, so load order and tier order disagree
            'vendor/acme/checkout' => [
                'module' => "['sequence' => ['after' => ['app/store']]]",
                'classes' => [
                    'OrderService' => pluginOrderService(),
                    'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
                ],
            ],
            'app/store' => [
                'classes' => ['GiftNotePlugin' => pluginOrderPlugin('GiftNotePlugin', 'gift')],
            ],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed stock gift');
    });

    it('runs plugins in the order of an app list around the marker', function (): void {
        $project = pluginOrderStore([
            'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins', 'ReserveStockPlugin']),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);
        $arrangement = $app->container->get(PluginArrangement::class);

        expect($app->container->get($project['ns'] . '\\OrderService')->place())
            ->toBe('placed fraud gift loyalty stock')
            ->and($arrangement->orderSetBy[$project['ns'] . '\\OrderService']['place']['before'])
            ->toBe('app/store');
    });

    it('lets an app list replace a vendor list, also one with a renamed plugin or no marker', function (): void {
        $project = pluginOrderStore([
            'vendor/acme/checkout' => pluginOrderList(['RenamedPlugin', 'ReserveStockPlugin']),
            'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins']),
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\OrderService')->place())
            ->toBe('placed fraud stock gift loyalty');
    });

    it('refuses to boot when two vendor modules list the same method', function (): void {
        $project = pluginOrderStore([
            'vendor/acme/checkout' => pluginOrderList(['ReserveStockPlugin', 'OtherPlugins']),
            'vendor/acme/gifting' => pluginOrderList(['GiftNotePlugin', 'OtherPlugins']),
        ]);
        $this->base = $project['base'];

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(function (PluginException $exception): void {
                expect($exception->getMessage())
                    ->toContain('acme/checkout')
                    ->toContain('acme/gifting');
            });
    });

    it('does not run a plugin that the app disabled', function (): void {
        $project = pluginOrderStore([
            'app/store' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class, \\{ns}\\TaxStampPlugin::class]]",
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);
        $invoice = $app->container->get($project['ns'] . '\\InvoiceService');

        expect($app->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed gift loyalty fraud')
            ->and($invoice->place())->toBe('placed')
            // Nothing is on for it, so it is the class itself and not an interceptor
            ->and($invoice::class)->toBe($project['ns'] . '\\InvoiceService');
    });

    it('runs a plugin that a vendor module disabled and the app enabled', function (): void {
        $project = pluginOrderStore([
            'vendor/acme/gifting' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]",
            'app/store' => "['enabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]",
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);
        $arrangement = $app->container->get(PluginArrangement::class);
        $first = $arrangement->chains[$project['ns'] . '\\OrderService']['place']['before'][0];

        expect($app->container->get($project['ns'] . '\\OrderService')->place())
            ->toBe('placed stock gift loyalty fraud')
            ->and($first->switchedBy)->toBe('app/store');
    });

    it('boots when a disabled plugin would be refused at registration', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => [
                'classes' => [
                    'OrderService' => 'final ' . pluginOrderService(),
                    'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
                ],
            ],
            'app/store' => ['module' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]"],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get($project['ns'] . '\\OrderService')->place())->toBe('placed');
    });

    it('refuses to boot for an invalid attribute on a plugin that the app disabled', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => [
                'classes' => [
                    'OrderService' => pluginOrderService(),
                    'ReserveStockPlugin' => str_replace(
                        '#[Before]',
                        '#[Before(sortOrder: 10)]',
                        pluginOrderPlugin('ReserveStockPlugin', 'stock'),
                    ),
                ],
            ],
            'app/store' => ['module' => "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]"],
        ]);
        $this->base = $project['base'];
        $message = "{$project['ns']}\\ReserveStockPlugin::place()";

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(PluginException::class, $message)
            // discovery:cache compiles the same modules, so it stops too
            ->and(fn (): array => pluginOrderCompileModules($project['base']))
            ->toThrow(PluginException::class, $message);
    });

    it('refuses to boot for a plugin attribute whose method is not a method name', function (
        string $attribute,
        string $value,
    ): void {
        $project = pluginOrderLooseProject($attribute);
        $this->base = $project['base'];
        $message = "Plugin method '{$project['ns']}\\ReserveStockPlugin::place()' has an invalid #[Before] "
            . "attribute: $value is not a method name";

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(PluginException::class, $message)
            ->and(fn (): array => pluginOrderCompileModules($project['base']))
            ->toThrow(PluginException::class, $message);
    })->with([
        'a leftover positional sort order' => ['#[Before(10)]', "'10'"],
        'a call' => ["#[Before(method: 'place()')]", "'place()'"],
        'a trailing newline' => ['#[Before(method: "place\\n")]', "'place\n'"],
        'nothing' => ["#[Before(method: '')]", "''"],
    ]);

    it('refuses that attribute also on a plugin that the app disabled', function (): void {
        $project = pluginOrderLooseProject(
            '#[Before(10)]',
            "['disabledPlugins' => [\\{ns}\\ReserveStockPlugin::class]]",
        );
        $this->base = $project['base'];
        $message = "{$project['ns']}\\ReserveStockPlugin::place()' has an invalid #[Before] attribute: '10'";

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(PluginException::class, $message)
            ->and(fn (): array => pluginOrderCompileModules($project['base']))
            ->toThrow(PluginException::class, $message);
    });

    it('rejects a plugin that an enabled module keeps outside src, naming module.php', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
            'app/store' => ['module' => "['disabledPlugins' => [\\{ns}\\LibPlugin::class]]"],
        ]);
        $this->base = $project['base'];
        mkdir("{$project['base']}/app/store/lib");
        $file = "{$project['base']}/app/store/lib/LibPlugin.php";
        file_put_contents(
            $file,
            "<?php\n\nnamespace {$project['ns']};\n\n" . pluginOrderPlugin('LibPlugin', 'lib') . "\n",
        );
        require_once $file;

        expect(pluginOrderBootError($project['base'])->getContext())
            ->toEndWith(" in {$project['base']}/app/store/module.php");
    });

    it('rejects a plugin that an enabled module keeps outside src', function (bool $symlinked): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
            'app/store' => ['module' => "['disabledPlugins' => [\\{ns}\\LibPlugin::class]]"],
        ]);
        $this->base = $project['base'];

        if ($symlinked) {
            // A path repository: the module directory is a link to a directory elsewhere
            rename("{$project['base']}/app/store", "{$project['base']}/store-package");
            symlink("{$project['base']}/store-package", "{$project['base']}/app/store");
        }

        mkdir("{$project['base']}/app/store/lib");
        $file = "{$project['base']}/app/store/lib/LibPlugin.php";
        file_put_contents(
            $file,
            "<?php\n\nnamespace {$project['ns']};\n\n" . pluginOrderPlugin('LibPlugin', 'lib') . "\n",
        );
        require_once $file;

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(function (PluginException $exception) use ($project): void {
                expect($exception->getMessage())
                    ->toContain("Module 'app/store'")
                    ->toContain("'{$project['ns']}\\LibPlugin'")
                    ->toContain('src/')
                    ->toContain('lib/LibPlugin.php');
            });
    })->with([
        'a plain module directory' => [false],
        'a symlinked module directory' => [true],
    ]);
});

/**
 * A store with a copy of a module: modules/a and app/a, both named x/a in their composer.json.
 *
 * @return array{base: string, ns: string}
 */
function pluginOrderNamesakeProject(): array
{
    $project = pluginOrderProject([
        'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
        'modules/a' => ['classes' => ['FirstPlugin' => pluginOrderPlugin('FirstPlugin', 'first')]],
        'app/a' => ['classes' => ['CopiedPlugin' => pluginOrderPlugin('CopiedPlugin', 'copy')]],
    ]);

    foreach (['modules/a', 'app/a'] as $dir) {
        $file = "{$project['base']}/$dir/composer.json";
        $composer = json_decode(file_get_contents($file), true);
        $composer['name'] = 'x/a';
        file_put_contents($file, json_encode($composer));
    }

    return $project;
}

describe('Module names and plugin targets', function (): void {
    beforeEach(function (): void {
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            pluginOrderCleanup($this->base);
        }
    });

    it('refuses two enabled modules with the same name', function (): void {
        $project = pluginOrderNamesakeProject();
        $this->base = $project['base'];

        expect(fn (): Application => pluginOrderBoot($project['base']))
            ->toThrow(function (ModuleException $exception) use ($project): void {
                expect($exception->getMessage())
                    ->toContain("'x/a'")
                    ->toContain("{$project['base']}/modules/a")
                    ->toContain("{$project['base']}/app/a");
            });
    });

    it('accepts a module whose namesake is disabled', function (string $disabled, string $trail): void {
        $project = pluginOrderNamesakeProject();
        $this->base = $project['base'];
        pluginOrderModulePhp($project, $disabled, "['enabled' => false]");
        // A module that requires the name is satisfied by the enabled copy, whichever comes last
        $file = "{$project['base']}/vendor/acme/checkout/composer.json";
        $composer = json_decode(file_get_contents($file), true);
        $composer['require'] = ['x/a' => '*'];
        file_put_contents($file, json_encode($composer));

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get("{$project['ns']}\\OrderService")->place())->toBe("placed $trail");
    })->with([
        'the first copy disabled' => ['modules/a', 'copy'],
        'the last copy disabled' => ['app/a', 'first'],
    ]);

    it('loads a module found twice through a symlink once', function (): void {
        // A path repository: Composer links the module in modules/ into vendor/
        $project = pluginOrderProject([
            'modules/a' => [
                'classes' => [
                    'OrderService' => pluginOrderService(),
                    'FirstPlugin' => pluginOrderPlugin('FirstPlugin', 'first'),
                ],
            ],
        ]);
        $this->base = $project['base'];
        mkdir("{$project['base']}/vendor/x");
        symlink("{$project['base']}/modules/a", "{$project['base']}/vendor/x/a");

        try {
            $app = pluginOrderBoot($project['base']);

            expect($app->modules)->toHaveCount(1)
                ->and($app->container->get("{$project['ns']}\\OrderService")->place())->toBe('placed first');
        } finally {
            unlink("{$project['base']}/vendor/x/a");
        }
    })->skip(PHP_OS_FAMILY === 'Windows', 'symlinks need privileges on Windows');

    it('runs a plugin whose target is written with a leading backslash', function (): void {
        $project = pluginOrderProject([
            'vendor/acme/checkout' => ['classes' => ['OrderService' => pluginOrderService()]],
            'app/store' => [
                'classes' => [
                    'FraudCheckPlugin' => str_replace(
                        'target: OrderService::class',
                        "target: '\\{ns}\\OrderService'",
                        pluginOrderPlugin('FraudCheckPlugin', 'fraud'),
                    ),
                ],
            ],
        ]);
        $this->base = $project['base'];

        $app = pluginOrderBoot($project['base']);

        expect($app->container->get("{$project['ns']}\\OrderService")->place())->toBe('placed fraud');
    });
});

/**
 * The error that stops the boot of the project.
 */
function pluginOrderBootError(
    string $base,
): PluginException {
    try {
        pluginOrderBoot($base);
    } catch (PluginException $exception) {
        return $exception;
    }

    Assert::fail('The project booted');
}

describe('Plugin errors of a module that is not yours', function (): void {
    beforeEach(function (): void {
        $this->base = null;
    });

    afterEach(function (): void {
        if ($this->base !== null) {
            pluginOrderCleanup($this->base);
        }
    });

    it('shows the path of module.php for a switch that names a missing plugin', function (): void {
        $project = pluginOrderStore([
            'vendor/acme/checkout' => "['disabledPlugins' => [\\{ns}\\OldLoyaltyPlugin::class]]",
        ]);
        $this->base = $project['base'];

        $error = pluginOrderBootError($project['base']);

        expect($error->getContext())->toBe(
            "While reading the plugin keys of module 'acme/checkout' in {$project['base']}/vendor/acme/checkout/module.php",
        );
    });

    it('shows the path of module.php for an entry with the wrong shape', function (): void {
        $project = pluginOrderStore(['vendor/acme/checkout' => "['disabledPlugins' => 'OldLoyaltyPlugin']"]);
        $this->base = $project['base'];

        $error = pluginOrderBootError($project['base']);

        expect($error->getContext())->toBe(
            "While reading the plugin keys of module 'acme/checkout' in {$project['base']}/vendor/acme/checkout/module.php",
        );
    });

    it('shows the path of the plugin file for a leftover sort order', function (string $attribute): void {
        $project = pluginOrderLooseProject($attribute);
        $this->base = $project['base'];
        // PHP reports the file of a class with every symlink resolved
        $file = realpath("{$project['base']}/app/store/src/ReserveStockPlugin.php");

        $error = pluginOrderBootError($project['base']);

        expect($error->getContext())->toBe(
            "While parsing plugin class '{$project['ns']}\\ReserveStockPlugin' in $file",
        );
    })->with([
        'named' => ['#[Before(sortOrder: 10)]'],
        'positional' => ['#[Before(10)]'],
    ]);

    it('says what to do when the module belongs to someone else', function (): void {
        $sentence = ' If this module is not yours, update it to a newer version, or report the problem to its author.';
        $entry = pluginOrderStore([
            'vendor/acme/checkout' => "['disabledPlugins' => [\\{ns}\\OldLoyaltyPlugin::class]]",
        ]);
        $attribute = pluginOrderLooseProject('#[Before(sortOrder: 10)]');
        $this->base = $entry['base'];

        try {
            expect(pluginOrderBootError($entry['base'])->getSuggestion())->toEndWith(
                'if the package is optional.' . $sentence,
            )
                ->and(pluginOrderBootError($attribute['base'])->getSuggestion())->toEndWith(
                    "'plugins' in module.php." . $sentence,
                );
        } finally {
            pluginOrderCleanup($attribute['base']);
        }
    });

    it('shows that path for every other entry that stops the boot', function (string $module): void {
        $project = pluginOrderStore(['vendor/acme/checkout' => $module]);
        $this->base = $project['base'];

        $error = pluginOrderBootError($project['base']);

        expect($error->getContext())->toEndWith(" in {$project['base']}/vendor/acme/checkout/module.php");
    })->with([
        'a missing target class' => ["['plugins' => [\\{ns}\\NoService::class => []]]"],
        'a missing target method' => ["['plugins' => [\\{ns}\\OrderService::class => ['ship' => []]]]"],
        'a class that is not a plugin' => ["['disabledPlugins' => [\\{ns}\\OrderService::class]]"],
        'a plugin that does not act there' => [
            "['plugins' => [\\{ns}\\OrderService::class => ['place' => ['disabled' => [\\{ns}\\TaxStampPlugin::class]]]]]",
        ],
        'a list without the marker' => [pluginOrderList(['ReserveStockPlugin'])],
        'a list naming a plugin twice' => [
            pluginOrderList(['ReserveStockPlugin', 'OtherPlugins', 'ReserveStockPlugin']),
        ],
    ]);
});

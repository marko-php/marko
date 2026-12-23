<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Plugin\StatementReader;

use Closure;
use Error;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginListStatement;
use Marko\Core\Plugin\PluginStatementReader;
use Marko\Core\Plugin\PluginSwitchStatement;
use PHPUnit\Framework\Assert;

class ReaderOrderService
{
    public function place(): void {}

    public function cancel(): void {}
}

class ReaderPriorityOrderService extends ReaderOrderService {}

class ReaderExpressOrderService extends ReaderPriorityOrderService {}

class ReaderNotAPlugin {}

/** Replaces ReaderOrderService without extending it. */
class ReaderUnrelatedService
{
    public function ship(): void {}
}

/** A plugin that discovery never saw, as in a module that is disabled. */
#[Plugin(target: ReaderOrderService::class)]
class ReaderDisabledModulePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ReaderOrderService::class)]
class ReaderFraudPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ReaderOrderService::class)]
class ReaderReceiptPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After(method: 'place')]
    public function sendReceipt(): void {}
}

/** What a test leaves behind, undone after each one. */
class TempDirectories
{
    /** @var array<string> */
    public static array $paths = [];

    /** @var array<Closure> */
    public static array $autoloaders = [];
}

/**
 * @param array<class-string> $pluginClasses
 * @return array<PluginDefinition>
 */
function readerDefinitions(
    array $pluginClasses = [ReaderFraudPlugin::class, ReaderReceiptPlugin::class],
): array {
    return array_map(new PluginDiscovery()->parsePluginClass(...), $pluginClasses);
}

/**
 * @param array<ModuleManifest> $modules
 * @return array{lists: array<PluginListStatement>, switches: array<PluginSwitchStatement>}
 */
function readStatements(
    array $modules,
    ?PreferenceRegistry $preferenceRegistry = null,
): array {
    return new PluginStatementReader()->read(
        $modules,
        readerDefinitions(),
        $preferenceRegistry ?? new PreferenceRegistry(),
    );
}

function readerException(
    Closure $read,
): PluginException {
    try {
        $read();
    } catch (PluginException $exception) {
        return $exception;
    }

    Assert::fail('No PluginException was thrown');
}

/**
 * A module in a directory of its own, whose composer.json suggests one package.
 *
 * @param array<class-string, array<string, array<string, array<int, class-string>>>> $plugins
 * @param array<int, class-string> $disabledPlugins
 */
function readerModuleSuggesting(
    string $package,
    array $plugins = [],
    array $disabledPlugins = [],
): ModuleManifest {
    $path = sys_get_temp_dir() . '/marko-statement-reader-' . bin2hex(random_bytes(8));
    mkdir($path, 0755, true);
    file_put_contents($path . '/composer.json', json_encode(['suggest' => [$package => 'Optional']]));
    TempDirectories::$paths[] = $path;

    return new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        path: $path,
        source: 'app',
        plugins: $plugins,
        disabledPlugins: $disabledPlugins,
    );
}

/**
 * A module that suggests marko/nope, with one autoloadable class file whose declaration is given.
 *
 * @return array{ModuleManifest, class-string}
 */
function readerModuleWithUnloadableClass(
    string $declaration,
): array {
    $module = readerModuleSuggesting('marko/nope');
    $namespace = 'Acme\\StatementReader\\Run' . bin2hex(random_bytes(6));
    $file = "$module->path/Target.php";
    file_put_contents(
        $file,
        "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n"
            . str_replace('TARGET', 'Target', $declaration) . "\n",
    );
    $autoloader = static function (string $class) use ($namespace, $file): void {
        if (
            $class === "$namespace\\Target"
            && is_file($file)
        ) {
            require_once $file;
        }
    };
    spl_autoload_register($autoloader);
    TempDirectories::$autoloaders[] = $autoloader;

    return [$module, "$namespace\\Target"];
}

beforeEach(fn () => DiscoverySkips::clear());

afterEach(function (): void {
    DiscoverySkips::clear();
    array_map(spl_autoload_unregister(...), TempDirectories::$autoloaders);
    TempDirectories::$autoloaders = [];

    foreach (TempDirectories::$paths as $path) {
        array_map(unlink(...), glob($path . '/*'));
        rmdir($path);
    }

    TempDirectories::$paths = [];
});

it('turns a list into a statement with the module, tier, target, method and timing', function (): void {
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'modules', plugins: [
        ReaderOrderService::class => [
            'place' => [
                'before' => [ReaderFraudPlugin::class, OtherPlugins::class],
                'after' => [OtherPlugins::class, ReaderReceiptPlugin::class],
            ],
        ],
    ]);

    expect(readStatements([$module])['lists'])->toEqual([
        new PluginListStatement(
            module: 'acme/checkout',
            source: 'modules',
            targetClass: ReaderOrderService::class,
            method: 'place',
            timing: 'before',
            plugins: [ReaderFraudPlugin::class, OtherPlugins::class],
        ),
        new PluginListStatement(
            module: 'acme/checkout',
            source: 'modules',
            targetClass: ReaderOrderService::class,
            method: 'place',
            timing: 'after',
            plugins: [OtherPlugins::class, ReaderReceiptPlugin::class],
        ),
    ]);
});

it('turns per-method and whole-plugin switches into switch statements', function (): void {
    $module = new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        source: 'app',
        plugins: [
            ReaderOrderService::class => [
                'place' => [
                    'disabled' => [ReaderFraudPlugin::class],
                    'enabled' => [ReaderReceiptPlugin::class],
                ],
            ],
        ],
        disabledPlugins: [ReaderReceiptPlugin::class],
        enabledPlugins: [ReaderFraudPlugin::class],
    );
    $statement = fn (string $pluginClass, bool $enabled, ?string $target, ?string $method) => new PluginSwitchStatement(
        module: 'acme/checkout',
        source: 'app',
        pluginClass: $pluginClass,
        enabled: $enabled,
        targetClass: $target,
        method: $method,
    );

    expect(readStatements([$module])['switches'])->toEqual([
        $statement(ReaderFraudPlugin::class, false, ReaderOrderService::class, 'place'),
        $statement(ReaderReceiptPlugin::class, true, ReaderOrderService::class, 'place'),
        $statement(ReaderReceiptPlugin::class, false, null, null),
        $statement(ReaderFraudPlugin::class, true, null, null),
    ]);
});

it('uses the final replacement of a target that a Preference replaces', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ReaderOrderService::class, ReaderPriorityOrderService::class);
    $preferenceRegistry->register(ReaderPriorityOrderService::class, ReaderExpressOrderService::class);
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app', plugins: [
        ReaderOrderService::class => [
            'place' => [
                'before' => [OtherPlugins::class],
                'disabled' => [ReaderFraudPlugin::class],
            ],
        ],
    ]);

    $statements = readStatements([$module], $preferenceRegistry);

    expect($statements['lists'][0]->targetClass)->toBe(ReaderExpressOrderService::class)
        ->and($statements['switches'][0]->targetClass)->toBe(ReaderExpressOrderService::class);
});

it('throws when a target class or a target method does not exist', function (
    string $target,
    string $method,
    string $problem,
): void {
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app', plugins: [
        $target => [$method => ['before' => [OtherPlugins::class]]],
    ]);

    $caught = readerException(fn () => readStatements([$module]));

    expect($caught->getMessage())->toBe("Module 'acme/checkout' has an invalid plugin entry in module.php: $problem")
        ->and($caught->getSuggestion())->toStartWith("Write it like this: 'plugins' => [");
})->with([
    'a missing class' => [
        'Acme\\Gone\\OrderService',
        'place',
        "'plugins' names the target class 'Acme\\Gone\\OrderService', but no class or interface with this name exists",
    ],
    'a missing method' => [
        ReaderOrderService::class,
        'refund',
        "'plugins' names '" . ReaderOrderService::class . "::refund()', but the class has no method refund()",
    ],
    'a method with another case' => [
        ReaderOrderService::class,
        'Place',
        "'plugins' names '" . ReaderOrderService::class . "::Place()', but the class has no method Place()",
    ],
]);

it('throws when a target class is written with another case', function (): void {
    $target = strtoupper(ReaderOrderService::class);
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app', plugins: [
        $target => ['place' => ['before' => [OtherPlugins::class]]],
    ]);

    expect(readerException(fn () => readStatements([$module]))->getMessage())
        ->toContain("'plugins' names the target class '$target'");
});

it('drops the block of a missing target class of a suggested package and records it', function (): void {
    $module = readerModuleSuggesting('initech/loyalty', plugins: [
        'Initech\\Loyalty\\PointsService' => ['add' => ['disabled' => [ReaderFraudPlugin::class]]],
    ]);

    $statements = readStatements([$module]);

    expect($statements)->toBe(['lists' => [], 'switches' => []])
        ->and(DiscoverySkips::all())->toHaveCount(1)
        ->and(DiscoverySkips::all()[0]->filePath)->toBe($module->path . '/module.php')
        ->and(DiscoverySkips::all()[0]->missingClass)->toBe('Initech\\Loyalty\\PointsService')
        ->and(DiscoverySkips::all()[0]->missingPackage)->toBe('initech/loyalty');
});

it('drops the block of a target class that needs a suggested package or was skipped', function (
    bool $readBefore,
): void {
    [$module, $target] = readerModuleWithUnloadableClass('class TARGET extends \\Marko\\Nope\\Foo {}');

    if ($readBefore) {
        new ClassFileParser()->loadClass("$module->path/Target.php", $target);
    }

    $module = new ModuleManifest(name: $module->name, version: '1.0.0', path: $module->path, plugins: [
        $target => ['place' => ['before' => [OtherPlugins::class]]],
    ]);

    expect(readStatements([$module]))->toBe(['lists' => [], 'switches' => []])
        ->and(array_column(DiscoverySkips::all(), 'missingPackage'))->toContain('marko/nope');
})->with([
    'the class file is read before' => [true],
    'the class file is not read yet' => [false],
]);

it('throws for a missing target class that only another module suggests', function (): void {
    $suggesting = readerModuleSuggesting('initech/loyalty', plugins: [
        'Initech\\Loyalty\\RewardService' => ['add' => ['before' => [OtherPlugins::class]]],
    ]);
    $other = new ModuleManifest(name: 'acme/shop', version: '1.0.0', source: 'app', plugins: $suggesting->plugins);

    expect(readerException(fn () => readStatements([$suggesting, $other]))->getMessage())
        ->toContain("Module 'acme/shop'")
        ->toContain("'Initech\\Loyalty\\RewardService'");
});

it('throws when a switch names a class that is missing, is not a plugin or does not act on that method', function (
    string $pluginClass,
    ?string $method,
    string $problem,
): void {
    $module = new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        source: 'app',
        plugins: $method === null ? [] : [ReaderOrderService::class => [$method => ['disabled' => [$pluginClass]]]],
        disabledPlugins: $method === null ? [$pluginClass] : [],
    );

    $caught = readerException(fn () => readStatements([$module]));

    expect($caught->getMessage())->toBe("Module 'acme/checkout' has an invalid plugin entry in module.php: $problem")
        ->and($caught->getSuggestion())->toStartWith(
            'Write it like this: ' . ($method === null ? "'disabledPlugins' => [" : "'plugins' => ["),
        );
})->with([
    'missing, whole plugin' => [
        'Acme\\Gone\\Plugin',
        null,
        "'disabledPlugins' names 'Acme\\Gone\\Plugin', but no class with this name exists",
    ],
    'missing, one method' => [
        'Acme\\Gone\\Plugin',
        'place',
        "'disabled' for '" . ReaderOrderService::class . "::place()' names 'Acme\\Gone\\Plugin', "
        . 'but no class with this name exists',
    ],
    'another case' => [
        strtoupper(ReaderFraudPlugin::class),
        null,
        "'disabledPlugins' names '" . strtoupper(ReaderFraudPlugin::class) . "', but no class with this name exists",
    ],
    'not a plugin' => [
        ReaderNotAPlugin::class,
        null,
        "'disabledPlugins' names '" . ReaderNotAPlugin::class . "', which is not a plugin: it has no #[Plugin] attribute",
    ],
    'does not act on the method' => [
        ReaderFraudPlugin::class,
        'cancel',
        "'disabled' for '" . ReaderOrderService::class . "::cancel()' names '" . ReaderFraudPlugin::class
        . "', which does not act on that method",
    ],
]);

it('checks a list entry at the timing of its list', function (): void {
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app');
    $check = fn (string $pluginClass, string $key): bool => new PluginStatementReader()->keepsEntry(
        $module,
        [$module],
        $pluginClass,
        readerDefinitions(),
        new PreferenceRegistry(),
        $key,
        ReaderOrderService::class,
        'place',
    );

    expect($check(ReaderFraudPlugin::class, 'before'))->toBeTrue()
        ->and($check(ReaderReceiptPlugin::class, 'after'))->toBeTrue()
        ->and(readerException(fn () => $check(ReaderReceiptPlugin::class, 'before'))->getMessage())
        ->toContain("which does not act on that method in 'before', only in 'after'")
        ->and(readerException(fn () => $check(ReaderFraudPlugin::class, 'after'))->getMessage())
        ->toContain("which does not act on that method in 'after', only in 'before'")
        ->and(readerException(fn () => $check(ReaderReceiptPlugin::class, 'before'))->getSuggestion())
        ->toContain("['before' => [MyPlugin::class, OtherPlugins::class]]");
});

it('never looks at the target of a plugin that is turned off everywhere', function (): void {
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app');
    $definition = new PluginDefinition(pluginClass: ReaderFraudPlugin::class, targetClass: 'Acme\\Gone\\Service');

    $keeps = new PluginStatementReader()->keepsEntry(
        $module,
        [$module],
        ReaderFraudPlugin::class,
        [$definition],
        new PreferenceRegistry(),
        'disabledPlugins',
    );

    expect($keeps)->toBeTrue();
});

it('drops a switch for a plugin that is skipped, suggested but not installed, or in a disabled module', function (
    string $case,
    ?string $method,
): void {
    [$module, $pluginClass] = match ($case) {
        'skipped' => readerModuleWithUnloadableClass('class TARGET extends \\Marko\\Nope\\Foo {}'),
        'suggested' => [readerModuleSuggesting('initech/loyalty'), 'Initech\\Loyalty\\LoyaltyPlugin'],
        'disabled module' => [readerModuleSuggesting('initech/loyalty'), ReaderDisabledModulePlugin::class],
    };
    $module = new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        path: $module->path,
        source: 'app',
        plugins: $method === null ? [] : [ReaderOrderService::class => [$method => ['disabled' => [$pluginClass]]]],
        disabledPlugins: $method === null ? [$pluginClass] : [],
    );

    expect(readStatements([$module])['switches'])->toBeEmpty()
        ->and(array_column(DiscoverySkips::all(), 'missingClass'))->toBe(match ($case) {
            'skipped' => ['Marko\\Nope\\Foo', 'Marko\\Nope\\Foo'],
            'suggested' => ['Initech\\Loyalty\\LoyaltyPlugin'],
            'disabled module' => [],
        });
})->with(['skipped', 'suggested', 'disabled module'])->with([
    'whole plugin' => [null],
    'one method' => ['place'],
]);

it('keeps a list whose entries do not exist without throwing', function (): void {
    $entries = ['Acme\\Gone\\Plugin', ReaderNotAPlugin::class, OtherPlugins::class];
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app', plugins: [
        ReaderOrderService::class => ['place' => ['before' => $entries]],
    ]);

    expect(readStatements([$module])['lists'][0]->plugins)->toBe($entries);
});

it('throws for an entry class that cannot be loaded and whose missing class nobody suggests', function (
    string $parent,
    string $thrown,
): void {
    [$module, $pluginClass] = readerModuleWithUnloadableClass("class TARGET extends $parent {}");
    $module = new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        path: $module->path,
        source: 'app',
        disabledPlugins: [$pluginClass],
    );

    expect(fn () => readStatements([$module]))->toThrow($thrown);
})->with([
    'a Marko class' => ['\\Marko\\Absent\\Base', ModuleException::class],
    'a third-party class' => ['\\Initech\\Absent\\Base', Error::class],
]);

it('accepts a listed method that only the replaced class has', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ReaderOrderService::class, ReaderUnrelatedService::class);
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'vendor', plugins: [
        ReaderOrderService::class => ['place' => ['before' => [OtherPlugins::class]]],
    ]);

    $statements = readStatements([$module], $preferenceRegistry);

    expect($statements['lists'])->toHaveCount(1)
        ->and($statements['lists'][0]->targetClass)->toBe(ReaderUnrelatedService::class);
});

it('names the class the module wrote when neither class has the method', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ReaderOrderService::class, ReaderUnrelatedService::class);
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'vendor', plugins: [
        ReaderOrderService::class => ['refund' => ['before' => [OtherPlugins::class]]],
    ]);

    $caught = readerException(fn () => readStatements([$module], $preferenceRegistry));

    expect($caught->getMessage())
        ->toContain("'plugins' names '" . ReaderOrderService::class . "::refund()'")
        ->not->toContain('ReaderUnrelatedService')
        ->and($caught->getSuggestion())->not->toContain('ReaderUnrelatedService');
});

it('rejects a missing class of a suggested package that is present as a module', function (
    array $plugins,
    array $disabledPlugins,
): void {
    $module = readerModuleSuggesting('initech/loyalty', $plugins, $disabledPlugins);
    $suggested = new ModuleManifest(name: 'initech/loyalty', version: '1.0.0', source: 'modules');

    expect(readerException(fn () => readStatements([$module, $suggested]))->getMessage())
        ->toContain("Module 'acme/checkout'")
        ->toContain('no class')
        ->and(DiscoverySkips::all())->toBeEmpty();
})->with([
    'a plugin' => [[], ['Initech\\Loyalty\\LoyaltyPlugn']],
    'a target' => [['Initech\\Loyalty\\PointsServce' => ['add' => ['before' => [OtherPlugins::class]]]], []],
]);

it('rejects a missing parent class of a suggested package that is present as a module', function (): void {
    [$module, $pluginClass] = readerModuleWithUnloadableClass('class TARGET extends \\Marko\\Nope\\Foo {}');
    $module = new ModuleManifest(
        name: 'acme/checkout',
        version: '1.0.0',
        path: $module->path,
        source: 'app',
        disabledPlugins: [$pluginClass],
    );
    $suggested = new ModuleManifest(name: 'marko/nope', version: '1.0.0', source: 'modules');

    expect(fn () => readStatements([$module, $suggested]))->toThrow(ModuleException::class);
});

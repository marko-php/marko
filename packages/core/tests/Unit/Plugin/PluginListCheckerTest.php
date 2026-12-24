<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Plugin\ListChecker;

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginListChecker;
use Marko\Core\Plugin\PluginListStatement;
use Marko\Core\Plugin\PluginStatementReader;
use PHPUnit\Framework\Assert;

class CheckerOrderService
{
    public function place(): void {}

    public function cancel(): void {}
}

#[Plugin(target: CheckerOrderService::class)]
class CheckerFraudPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: CheckerOrderService::class)]
class CheckerStockPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: CheckerOrderService::class)]
class CheckerReceiptPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After(method: 'place')]
    public function sendReceipt(): void {}
}

/** A plugin that discovery never saw, as in a module that is disabled. */
#[Plugin(target: CheckerOrderService::class)]
class CheckerDisabledModulePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

interface CheckerStorage
{
    public function save(): void;
}

class CheckerRepository implements CheckerStorage
{
    public function save(): void {}
}

#[Plugin(target: CheckerOrderService::class)]
class CheckerUnrelatedSavePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'place')]
    public function save(): void {}
}

#[Plugin(target: CheckerStorage::class)]
class CheckerStoragePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function save(): void {}
}

/** What a test leaves behind, undone after each one. */
class TempDirectory
{
    /** @var array<string> */
    public static array $paths = [];
}

beforeEach(fn () => DiscoverySkips::clear());

afterEach(function (): void {
    DiscoverySkips::clear();

    foreach (TempDirectory::$paths as $path) {
        unlink("$path/composer.json");
        rmdir($path);
    }

    TempDirectory::$paths = [];
});

/**
 * @param array<int, class-string> $plugins
 */
function checkerList(
    array $plugins,
    string $method = 'place',
): PluginListStatement {
    return new PluginListStatement(
        module: 'acme/checkout',
        source: 'app',
        targetClass: CheckerOrderService::class,
        method: $method,
        timing: 'before',
        plugins: $plugins,
    );
}

function checkList(
    PluginListStatement $list,
    ?ModuleManifest $module = null,
): PluginListStatement {
    return new PluginListChecker()->check(
        $list,
        [
            new ModuleManifest(name: 'acme/shop', version: '1.0.0', source: 'vendor'),
            $module ?? new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app'),
        ],
        array_map(
            new PluginDiscovery()->parsePluginClass(...),
            [CheckerFraudPlugin::class, CheckerStockPlugin::class, CheckerReceiptPlugin::class],
        ),
        new PreferenceRegistry(),
    );
}

function checkerException(
    PluginListStatement $list,
): PluginException {
    try {
        checkList($list);
    } catch (PluginException $exception) {
        return $exception;
    }

    Assert::fail('No PluginException was thrown');
}

it('returns a valid list unchanged', function (): void {
    $list = checkerList([CheckerFraudPlugin::class, OtherPlugins::class, CheckerStockPlugin::class]);

    expect(checkList($list))->toEqual($list);
});

it('throws when the list has no OtherPlugins marker', function (): void {
    $exception = checkerException(checkerList([CheckerFraudPlugin::class, CheckerStockPlugin::class]));
    $target = CheckerOrderService::class;

    expect($exception->getMessage())->toBe(
        "Module 'acme/checkout' has an invalid plugin entry in module.php: "
        . "the 'before' list for '$target::place()' has no OtherPlugins::class marker",
    )->and($exception->getSuggestion())->toContain(
        "'plugins' => [\\$target::class => ['place' => ['before' => [\\" . CheckerFraudPlugin::class
        . '::class, \\' . CheckerStockPlugin::class . '::class, OtherPlugins::class]]]]',
    )->toContain('first, between two plugins, or last');
});

it('throws when the list has the marker more than once or names a plugin twice', function (
    array $plugins,
    string $twice,
    array $kept,
): void {
    $exception = checkerException(checkerList($plugins));
    $target = CheckerOrderService::class;
    $line = implode(', ', array_map(
        fn (string $plugin): string => $plugin === OtherPlugins::class ? 'OtherPlugins::class' : "\\$plugin::class",
        $kept,
    ));

    expect($exception->getMessage())->toBe(
        "Module 'acme/checkout' has an invalid plugin entry in module.php: "
        . "the 'before' list for '$target::place()' names $twice more than once",
    )->and($exception->getSuggestion())->toContain(
        "'plugins' => [\\$target::class => ['place' => ['before' => [$line]]]]",
    );
})->with([
    'the marker' => [
        [OtherPlugins::class, CheckerFraudPlugin::class, OtherPlugins::class],
        'OtherPlugins::class',
        [OtherPlugins::class, CheckerFraudPlugin::class],
    ],
    'a plugin' => [
        [CheckerFraudPlugin::class, OtherPlugins::class, CheckerFraudPlugin::class],
        "'" . CheckerFraudPlugin::class . "'",
        [CheckerFraudPlugin::class, OtherPlugins::class],
    ],
]);

it('throws when an entry does not exist or is not a plugin', function (
    string $entry,
    string $problem,
): void {
    $exception = checkerException(checkerList([$entry, OtherPlugins::class]));
    $target = CheckerOrderService::class;

    expect($exception->getMessage())->toBe(
        "Module 'acme/checkout' has an invalid plugin entry in module.php: "
        . "'before' for '$target::place()' names $problem",
    )->and($exception->getSuggestion())->toContain(
        "'plugins' => [\\$target::class => ['place' => ['before' => [MyPlugin::class, OtherPlugins::class]]]]",
    );
})->with([
    'a missing class' => ['Acme\\Gone\\Plugin', "'Acme\\Gone\\Plugin', but no class with this name exists"],
    'not a plugin' => [
        CheckerOrderService::class,
        "'" . CheckerOrderService::class . "', which is not a plugin: it has no #[Plugin] attribute",
    ],
]);

it('throws when a plugin does not act on that method and says so when it acts at the other timing', function (
    string $entry,
    string $method,
    string $problem,
): void {
    $exception = checkerException(checkerList([$entry, OtherPlugins::class], method: $method));
    $target = CheckerOrderService::class;

    expect($exception->getMessage())->toBe(
        "Module 'acme/checkout' has an invalid plugin entry in module.php: "
        . "'before' for '$target::$method()' names '$entry', which does not act on that method$problem",
    )->and($exception->getSuggestion())->toContain(
        "'plugins' => [\\$target::class => ['$method' => ['before' => [MyPlugin::class, OtherPlugins::class]]]]",
    );
})->with([
    'another method' => [CheckerFraudPlugin::class, 'cancel', ''],
    'the other timing' => [CheckerReceiptPlugin::class, 'place', " in 'before', only in 'after'"],
]);

it('refuses a plugin in a class list that acts on neither the class nor its interfaces', function (): void {
    $list = new PluginListStatement(
        module: 'acme/checkout',
        source: 'app',
        targetClass: CheckerRepository::class,
        method: 'save',
        timing: 'before',
        plugins: [CheckerUnrelatedSavePlugin::class, OtherPlugins::class],
    );

    expect(fn () => new PluginListChecker()->check(
        $list,
        [new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app')],
        [new PluginDiscovery()->parsePluginClass(CheckerUnrelatedSavePlugin::class)],
        new PreferenceRegistry(),
    ))->toThrow(function (PluginException $exception): void {
        expect($exception->getMessage())
            ->toContain("names '" . CheckerUnrelatedSavePlugin::class . "', which does not act on that method")
            ->and($exception->getSuggestion())->toContain(
                "for this method of '" . CheckerRepository::class . "' or of an interface it implements ('"
                . CheckerStorage::class . "')",
            );
    });
});

it('names the interface to use for a switch under a class that names its plugin', function (string $key): void {
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', source: 'app');

    expect(fn () => new PluginStatementReader()->keepsEntry(
        $module,
        [$module],
        CheckerStoragePlugin::class,
        [new PluginDiscovery()->parsePluginClass(CheckerStoragePlugin::class)],
        new PreferenceRegistry(),
        $key,
        CheckerRepository::class,
        'save',
    ))->toThrow(function (PluginException $exception) use ($key): void {
        expect($exception->getMessage())
            ->toContain("which targets the interface '" . CheckerStorage::class . "'")
            ->and($exception->getSuggestion())->toContain(
                "'plugins' => [\\" . CheckerStorage::class . "::class => ['save' => ['$key' => [\\"
                . CheckerStoragePlugin::class . '::class]]]]',
            );
    });
})->with(['disabled', 'enabled']);

it('drops and records an entry of a suggested package that is not installed', function (): void {
    $path = sys_get_temp_dir() . '/marko-list-checker-' . bin2hex(random_bytes(8));
    mkdir($path, 0755, true);
    file_put_contents($path . '/composer.json', json_encode(['suggest' => ['initech/loyalty' => 'Optional']]));
    TempDirectory::$paths[] = $path;
    $module = new ModuleManifest(name: 'acme/checkout', version: '1.0.0', path: $path, source: 'app');
    $missing = 'Initech\\Loyalty\\LoyaltyPlugin';

    $checked = checkList(
        checkerList([$missing, CheckerFraudPlugin::class, OtherPlugins::class]),
        $module,
    );

    expect($checked)->toEqual(checkerList([CheckerFraudPlugin::class, OtherPlugins::class]))
        ->and(DiscoverySkips::all())->toHaveCount(1)
        ->and(DiscoverySkips::all()[0]->filePath)->toBe("$path/module.php")
        ->and(DiscoverySkips::all()[0]->missingClass)->toBe($missing)
        ->and(DiscoverySkips::all()[0]->missingPackage)->toBe('initech/loyalty');
});

it('drops a plugin that discovery skipped or whose module is disabled', function (string $entry): void {
    // The skip discovery records for a plugin class file that needs a package that is not installed
    DiscoverySkips::record(new DiscoverySkip(
        '/packages/loyalty/src/SkippedPlugin.php',
        'Acme\\Loyalty\\SkippedPlugin',
        'Marko\\Nope\\Foo',
        'marko/nope',
    ));

    $checked = checkList(checkerList([$entry, OtherPlugins::class, CheckerFraudPlugin::class]));

    expect($checked->plugins)->toBe([OtherPlugins::class, CheckerFraudPlugin::class]);
})->with([
    'skipped' => ['Acme\\Loyalty\\SkippedPlugin'],
    'disabled module' => [CheckerDisabledModulePlugin::class],
]);

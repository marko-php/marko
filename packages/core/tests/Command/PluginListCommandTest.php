<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Attributes\Command;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Commands\PluginListCommand;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginChainEntry;

require_once __DIR__ . '/../Feature/Plugin/PluginOrderProject.php';

/**
 * What `marko plugin:list` prints for the application.
 *
 * @param array<string> $arguments
 */
function pluginListOutput(
    Application $app,
    array $arguments = [],
): string {
    $stream = fopen('php://memory', 'r+');
    $app->container->get(PluginListCommand::class)->execute(
        new Input(['marko', 'plugin:list', ...$arguments]),
        new Output($stream),
    );
    rewind($stream);
    $output = (string) stream_get_contents($stream);
    fclose($stream);

    return $output;
}

/**
 * An after plugin on OrderService::place(), added to app/store.
 *
 * @param array{base: string, ns: string} $project
 */
function pluginListAfterPlugin(
    array $project,
): void {
    file_put_contents(
        "{$project['base']}/app/store/src/ReceiptPlugin.php",
        "<?php\n\nnamespace {$project['ns']};\n\nuse Marko\\Core\\Attributes\\After;\n"
            . "use Marko\\Core\\Attributes\\Plugin;\n\n#[Plugin(target: OrderService::class)]\n"
            . "class ReceiptPlugin\n{\n    #[After]\n    public function place(string \$result): string\n"
            . "    {\n        return \$result;\n    }\n}\n",
    );
}

/**
 * The given output lines without the column padding.
 *
 * @return list<string>
 */
function pluginListLines(
    string $output,
): array {
    return array_map(
        fn (string $line): string => (string) preg_replace('/(?<=\S) {2,}/', ' ', $line),
        explode("\n", rtrim($output, "\n")),
    );
}

afterEach(function (): void {
    if (isset($this->base)) {
        pluginOrderCleanup($this->base);
    }
});

it('lists the plugins of every method in run order', function (): void {
    $project = pluginOrderStore();
    $this->base = $project['base'];
    $ns = $project['ns'];
    pluginListAfterPlugin($project);

    $output = pluginListOutput(pluginOrderBoot($project['base']));

    // What follows the module of a plugin is left to the next test
    $lines = array_map(
        fn (string $line): string => (string) preg_replace('/^( {4}\S+ +\S+ \S+).*$/', '$1', $line),
        pluginListLines($output),
    );

    expect($lines)->toBe([
        "$ns\\InvoiceService::place()",
        '  before',
        "    1. $ns\\TaxStampPlugin acme/checkout",
        '',
        "$ns\\OrderService::place()",
        '  before',
        "    1. $ns\\ReserveStockPlugin acme/checkout",
        "    2. $ns\\GiftNotePlugin acme/gifting",
        "    3. $ns\\LoyaltyPlugin modules/loyalty",
        "    4. $ns\\FraudCheckPlugin app/store",
        '  after',
        "    1. $ns\\ReceiptPlugin app/store",
    ]);
});

it('says which module placed a plugin or that it runs at the marker', function (): void {
    $project = pluginOrderStore([
        'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins', 'ReserveStockPlugin']),
    ]);
    $this->base = $project['base'];
    $ns = $project['ns'];

    $lines = pluginListLines(pluginListOutput(pluginOrderBoot($project['base'])));

    expect(array_slice($lines, 4))->toBe([
        "$ns\\OrderService::place()",
        '  before (order set by app/store)',
        "    1. $ns\\FraudCheckPlugin app/store placed by app/store",
        "    2. $ns\\GiftNotePlugin acme/gifting at the marker",
        "    3. $ns\\LoyaltyPlugin modules/loyalty at the marker",
        "    4. $ns\\ReserveStockPlugin acme/checkout placed by app/store",
    ])->and($lines[2])->toBe("    1. $ns\\TaxStampPlugin acme/checkout at the marker");
});

it('shows a disabled plugin without a number and names the module that disabled it', function (): void {
    $project = pluginOrderStore([
        'modules/loyalty' => "['disabledPlugins' => [\\{ns}\\GiftNotePlugin::class]]",
        'app/store' => "['disabledPlugins' => [\\{ns}\\LoyaltyPlugin::class, \\{ns}\\TaxStampPlugin::class], "
            . "'enabledPlugins' => [\\{ns}\\GiftNotePlugin::class]]",
    ]);
    $this->base = $project['base'];
    $ns = $project['ns'];

    $lines = pluginListLines(pluginListOutput(pluginOrderBoot($project['base'])));

    expect($lines)->toBe([
        "$ns\\InvoiceService::place()",
        '  before',
        "    - $ns\\TaxStampPlugin acme/checkout disabled by app/store",
        '',
        "$ns\\OrderService::place()",
        '  before',
        "    1. $ns\\ReserveStockPlugin acme/checkout at the marker",
        "    2. $ns\\GiftNotePlugin acme/gifting at the marker, enabled by app/store",
        "    - $ns\\LoyaltyPlugin modules/loyalty disabled by app/store",
        "    3. $ns\\FraudCheckPlugin app/store at the marker",
    ]);
});

it('filters by full or short class name, with or without a method', function (
    string $filter,
    array $methods,
): void {
    $project = pluginOrderStore();
    $this->base = $project['base'];
    $ns = $project['ns'];
    // A target with plugins on two methods
    $files = [
        'RefundService' => "class RefundService\n{\n    public function place(string \$trail = ''): void {}\n\n"
            . "    public function cancel(string \$trail = ''): void {}\n}",
        'RefundPlacePlugin' => pluginOrderPlugin('RefundPlacePlugin', 'refund', 'RefundService'),
        'RefundCancelPlugin' => pluginOrderPlugin('RefundCancelPlugin', 'cancel', 'RefundService', 'cancel'),
    ];

    foreach ($files as $class => $source) {
        file_put_contents("{$project['base']}/app/store/src/$class.php", "<?php\n\nnamespace $ns;\n\n$source\n");
    }

    $app = pluginOrderBoot($project['base']);

    $output = pluginListOutput($app, [str_replace('{ns}', $ns, $filter)]);

    preg_match_all('/^\S+\\\\(\w+::\w+)\(\)$/m', $output, $matches);
    expect($matches[1])->toBe($methods);
})->with([
    'a full class name' => ['{ns}\\RefundService', ['RefundService::cancel', 'RefundService::place']],
    'a full class name with a leading backslash' => ['\\{ns}\\OrderService', ['OrderService::place']],
    'a short class name' => ['OrderService', ['OrderService::place']],
    'a full class name and method' => ['{ns}\\RefundService::cancel', ['RefundService::cancel']],
    'a short class name and method' => ['RefundService::place', ['RefundService::place']],
]);

it('prints each replaced list and its module below the run order', function (): void {
    $project = pluginOrderStore([
        // Names a plugin that no longer exists
        'vendor/acme/checkout' => pluginOrderList(['RemovedPlugin', 'OtherPlugins', 'ReserveStockPlugin']),
        'modules/loyalty' => pluginOrderList(['OtherPlugins', 'LoyaltyPlugin']),
        'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins']),
    ]);
    $this->base = $project['base'];
    $ns = $project['ns'];
    pluginListAfterPlugin($project);

    $lines = pluginListLines(pluginListOutput(pluginOrderBoot($project['base']), ['OrderService']));

    expect(array_slice($lines, 6))->toBe([
        '    Replaced list of acme/checkout:',
        "       $ns\\RemovedPlugin",
        '       (other plugins)',
        "       $ns\\ReserveStockPlugin",
        '    Replaced list of modules/loyalty:',
        '       (other plugins)',
        "       $ns\\LoyaltyPlugin",
        '  after',
        "    1. $ns\\ReceiptPlugin app/store at the marker",
    ])->and($lines[1])->toBe('  before (order set by app/store)');
});

it('prints a replaced list of a method and timing that no plugin acts on', function (): void {
    $list = fn (string $plugins): string => "['plugins' => [\\{ns}\\OrderService::class => "
        . "['place' => ['after' => [$plugins]]]]]";
    $project = pluginOrderStore([
        'vendor/acme/checkout' => $list('\\{ns}\\RemovedPlugin::class, \\Marko\\Core\\Plugin\\OtherPlugins::class'),
        'app/store' => $list('\\Marko\\Core\\Plugin\\OtherPlugins::class'),
    ]);
    $this->base = $project['base'];
    $ns = $project['ns'];

    $lines = pluginListLines(pluginListOutput(pluginOrderBoot($project['base']), ['OrderService']));

    expect(array_slice($lines, 6))->toBe([
        '  after (order set by app/store)',
        '    Replaced list of acme/checkout:',
        "       $ns\\RemovedPlugin",
        '       (other plugins)',
    ]);
});

it('says when no plugin matches', function (
    array $modules,
    array $arguments,
    string $expected,
): void {
    $project = pluginOrderProject($modules);
    $this->base = $project['base'];

    expect(pluginListOutput(pluginOrderBoot($project['base']), $arguments))->toBe($expected);
})->with([
    'a filter that matches nothing' => [
        ['vendor/acme/checkout' => ['classes' => [
            'OrderService' => pluginOrderService(),
            'ReserveStockPlugin' => pluginOrderPlugin('ReserveStockPlugin', 'stock'),
        ]]],
        ['OrderService::cancel'],
        "No plugins match 'OrderService::cancel'\n",
    ],
    'an application without plugins' => [[], [], "No plugins registered\n"],
]);

it('shows a replaced target once under its replacement', function (string $filter): void {
    $project = pluginOrderStore();
    $this->base = $project['base'];
    $ns = $project['ns'];
    file_put_contents(
        "{$project['base']}/app/store/src/StoreOrderService.php",
        "<?php\n\nnamespace $ns;\n\nuse Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: OrderService::class)]\nclass StoreOrderService extends OrderService {}\n",
    );

    $output = pluginListOutput(pluginOrderBoot($project['base']), [str_replace('{ns}', $ns, $filter)]);

    preg_match_all('/^\S+\\\\(\w+::\w+)\(\)$/m', $output, $matches);
    expect($matches[1])->toContain('StoreOrderService::place')
        ->not->toContain('OrderService::place')
        ->and($output)->toContain("$ns\\ReserveStockPlugin");
})->with([
    'no filter' => [''],
    'the new short name' => ['StoreOrderService'],
    'the old short name' => ['OrderService'],
    'the old full name and method' => ['{ns}\\OrderService::place'],
]);

it('finds a replacement by each of two old class names that share it', function (string $filter): void {
    // No boot can give two classes one replacement through #[Preference], so the registry is filled by hand
    $preferenceRegistry = new PreferenceRegistry();
    // No plugin is declared on Trolley, so the arrangement has nothing under that name
    $preferenceRegistry->register('Acme\\Trolley', 'Store\\StoreCart');
    $preferenceRegistry->register('Acme\\Cart', 'Store\\StoreCart');
    $preferenceRegistry->register('Acme\\Basket', 'Store\\StoreCart');
    $chains = ['add' => ['before' => [new PluginChainEntry('Store\\StockPlugin', 'app/store', true)]]];
    $arrangement = new PluginArrangement(chains: [
        'Acme\\Basket' => $chains,
        'Acme\\Cart' => $chains,
        'Store\\StoreCart' => $chains,
    ]);
    $stream = fopen('php://memory', 'r+');

    new PluginListCommand($arrangement, $preferenceRegistry)->execute(
        new Input(['marko', 'plugin:list', $filter]),
        new Output($stream),
    );
    rewind($stream);

    expect(stream_get_contents($stream))->toStartWith("Store\\StoreCart::add()\n");
})->with([
    'the full first name' => ['Acme\\Cart'],
    'the full second name' => ['Acme\\Basket'],
    'the short first name' => ['Cart'],
    'the short second name' => ['Basket'],
    'the full first name and method' => ['\\Acme\\Cart::add'],
    'the full name of a class no plugin is declared on' => ['\\Acme\\Trolley'],
]);

it('prints the same from the discovery cache as on a live boot', function (): void {
    $project = pluginOrderStore([
        'vendor/acme/checkout' => pluginOrderList(['ReserveStockPlugin', 'OtherPlugins']),
        'app/store' => pluginOrderList(['FraudCheckPlugin', 'OtherPlugins']),
        'modules/loyalty' => "['disabledPlugins' => [\\{ns}\\GiftNotePlugin::class]]",
    ]);
    $this->base = $project['base'];
    file_put_contents(
        "{$project['base']}/app/store/src/StoreOrderService.php",
        "<?php\n\nnamespace {$project['ns']};\n\nuse Marko\\Core\\Attributes\\Preference;\n\n"
            . "#[Preference(replaces: OrderService::class)]\nclass StoreOrderService extends OrderService {}\n",
    );
    // Only the environment of this test decides whether the second boot reads the cache, and where it is
    $saved = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        $saved[$key] = [$_ENV[$key] ?? null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = 'production';

    try {
        $live = pluginOrderBoot($project['base']);
        pluginOrderCompile($live);
        $cached = pluginOrderCachedBoot($project['base']);
    } finally {
        foreach ($saved as $key => [$env, $process]) {
            unset($_ENV[$key]);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    }

    expect(pluginListOutput($cached))->toBe(pluginListOutput($live))
        ->toContain('StoreOrderService::place()')
        ->toContain('Replaced list of acme/checkout:')
        ->toContain('disabled by modules/loyalty');
});

it('is the plugin:list command, which changes nothing', function (): void {
    $command = new ReflectionClass(PluginListCommand::class)->getAttributes(Command::class)[0]->newInstance();

    expect($command->name)->toBe('plugin:list')
        ->and($command->description)->toBe('Show the plugins on each method, in run order')
        ->and($command->destructive)->toBeFalse();
});

<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests\Feature\DashboardWidgets;

use LogicException;
use Marko\Admin\Exceptions\AdminException;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\LogLevel;
use Marko\Testing\Fake\FakeLogger;
use Marko\Testing\Http\TestClient;
use RuntimeException;
use Throwable;

const WIDGETS_BASE_PACKAGES = [
    'admin',
    'admin-auth',
    'admin-panel',
    'authentication',
    'cache',
    'cache-array',
    'clock',
    'config',
    'core',
    'database',
    'database-sqlite',
    'encryption',
    'encryption-openssl',
    'ratelimiter',
    'routing',
    'security',
    'session',
    'session-file',
    'validation',
    'view',
];

const WIDGETS_ENGINES = [
    'latte' => [['view-latte', 'admin-panel-latte']],
    'twig' => [['view-twig', 'admin-panel-twig']],
];

const WIDGETS_FAILURES = [
    'latte, render' => [['view-latte', 'admin-panel-latte'], 'render'],
    'latte, constructor' => [['view-latte', 'admin-panel-latte'], 'constructor'],
    'twig, render' => [['view-twig', 'admin-panel-twig'], 'render'],
    'twig, constructor' => [['view-twig', 'admin-panel-twig'], 'constructor'],
];

/**
 * A widget fixture. Every key is optional.
 *
 * - module: 'shop' or 'extra' (a second module that requires the first)
 * - permission, sortOrder: passed to #[DashboardWidget]
 * - constructor: PHP statements run in the constructor, after the counter is raised
 * - render: PHP expression the widget's render() returns, after the counter is raised
 *
 * @param array{module?: string, permission?: string, sortOrder?: int, constructor?: string, render?: string} $options
 * @return array<string, mixed>
 */
function widget(
    string $class,
    string $id,
    string $label,
    array $options = [],
): array {
    return ['class' => $class, 'id' => $id, 'label' => $label] + $options;
}

/**
 * A project in a temp folder with the admin packages symlinked in and two app modules:
 * shop (a section with one menu item, the widgets and a template of its own) and extra
 * (requires shop, so it loads after it).
 *
 * @param array<string> $enginePackages
 * @param array<array<string, mixed>> $widgets see widget()
 * @param array<string> $permissions every permission a widget names, declared on the shop section
 * @param string $moduleConfig PHP array body for app/shop/module.php
 * @return array{base: string, shop: string, extra: string}
 */
function widgetsProject(
    array $enginePackages,
    array $widgets,
    array $permissions = [],
    string $moduleConfig = '',
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespaces = ['shop' => "WidgetsShop$id", 'extra' => "WidgetsExtra$id"];
    $base = sys_get_temp_dir() . "/marko-dashboard-widgets-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach ([...WIDGETS_BASE_PACKAGES, ...$enginePackages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );
    file_put_contents(
        "$base/config/encryption.php",
        "<?php\n\nreturn ['key' => " . var_export(base64_encode(random_bytes(32)), true) . "];\n",
    );

    foreach (['shop' => [], 'extra' => ['app/shop' => '*']] as $module => $require) {
        mkdir("$base/app/$module/src", 0755, true);
        file_put_contents("$base/app/$module/composer.json", json_encode([
            'name' => "app/$module",
            'require' => (object) $require,
            'autoload' => ['psr-4' => ["{$namespaces[$module]}\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ]));
    }

    mkdir("$base/app/shop/resources/views/widget", 0755, true);
    file_put_contents("$base/app/shop/resources/views/widget/hello.latte", '<p class="hello">Hello {$name}</p>');
    file_put_contents("$base/app/shop/resources/views/widget/hello.twig", '<p class="hello">Hello {{ name }}</p>');

    if ($moduleConfig !== '') {
        file_put_contents(
            "$base/app/shop/module.php",
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n$moduleConfig\n];\n",
        );
    }

    file_put_contents("$base/app/shop/src/ShopSection.php", widgetsSectionClass($namespaces['shop'], $permissions));

    foreach ($widgets as $spec) {
        $module = $spec['module'] ?? 'shop';
        file_put_contents(
            "$base/app/$module/src/{$spec['class']}.php",
            widgetsClass($namespaces[$module], $spec),
        );
    }

    return ['base' => $base, ...$namespaces];
}

/**
 * @param array<string> $permissions
 */
function widgetsSectionClass(
    string $namespace,
    array $permissions,
): string {
    $attributes = "#[AdminPermission(id: 'shop.orders.view', label: 'View orders')]\n";

    foreach ($permissions as $permission) {
        $attributes .= '#[AdminPermission(id: ' . var_export($permission, true) . ", label: 'Widget permission')]\n";
    }

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Admin\\Attributes\\AdminPermission;
        use Marko\\Admin\\Attributes\\AdminSection;
        use Marko\\Admin\\Contracts\\AdminSectionInterface;
        use Marko\\Admin\\MenuItem;

        #[AdminSection(id: 'shop', label: 'Shop', icon: 'box', sortOrder: 10)]
        $attributes class ShopSection implements AdminSectionInterface
        {
            public function getId(): string { return 'shop'; }
            public function getLabel(): string { return 'Shop'; }
            public function getIcon(): string { return 'box'; }
            public function getSortOrder(): int { return 10; }

            public function getMenuItems(): array
            {
                return [new MenuItem(id: 'orders', label: 'Orders', url: '/admin/orders', permission: 'shop.orders.view')];
            }
        }

        PHP;
}

/**
 * @param array<string, mixed> $spec see widget()
 */
function widgetsClass(
    string $namespace,
    array $spec,
): string {
    $attribute = sprintf(
        '#[DashboardWidget(id: %s, label: %s, permission: %s, sortOrder: %d)]',
        var_export($spec['id'], true),
        var_export($spec['label'], true),
        var_export($spec['permission'] ?? '', true),
        $spec['sortOrder'] ?? 0,
    );
    $constructor = $spec['constructor'] ?? '';
    $render = $spec['render'] ?? var_export('<p class="body-' . $spec['id'] . '">' . $spec['id'] . '</p>', true);

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Admin\\Attributes\\DashboardWidget;
        use Marko\\Admin\\Contracts\\DashboardWidgetInterface;
        use Marko\\View\\ViewInterface;

        $attribute
        class {$spec['class']} implements DashboardWidgetInterface
        {
            public static int \$constructed = 0;
            public static int \$rendered = 0;

            public function __construct(
                private readonly ViewInterface \$view,
            ) {
                self::\$constructed++;
                $constructor
            }

            public function render(): string
            {
                self::\$rendered++;

                return $render;
            }
        }

        PHP;
}

/**
 * An admin who may see the shop section plus the given permissions.
 */
function widgetsAdminUser(
    string ...$permissionKeys,
): AdminUser {
    return widgetsUser(['shop.orders.view', ...$permissionKeys]);
}

/**
 * @param array<string> $permissionKeys
 */
function widgetsUser(
    array $permissionKeys,
): AdminUser {
    $role = new Role();
    $role->id = 1;
    $role->name = 'Editor';
    $role->slug = 'editor';
    $role->isSuperAdmin = '0';

    $user = new AdminUser();
    $user->id = 5;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: [$role], permissionKeys: $permissionKeys);

    return $user;
}

/**
 * Boot the project live and compile the discovery cache with the real discovery:cache command.
 */
function widgetsCompileDiscoveryCache(
    string $base,
): void {
    $app = new Application(vendorPath: "$base/vendor", modulesPath: "$base/modules", appPath: "$base/app");
    $stream = fopen('php://memory', 'w+');

    try {
        $app->initialize(false);
        $exitCode = $app->commandRunner->run(
            'discovery:cache',
            new Input(['marko', 'discovery:cache']),
            new Output($stream),
        );
        rewind($stream);
        $output = (string) stream_get_contents($stream);
    } finally {
        fclose($stream);
        $app->shutdown();
    }

    if ($exitCode !== 0) {
        throw new RuntimeException("discovery:cache failed:\n$output");
    }
}

function widgetsCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            widgetsCleanup("$path/$item");
        }
    }

    rmdir($path);
}

beforeEach(function (): void {
    $this->projects = [];
    $this->savedEnv = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    $_ENV['APP_ENV'] = 'production';
});

afterEach(function (): void {
    foreach ($this->savedEnv as $key => [$env, $process]) {
        unset($_ENV[$key]);
        putenv($key);

        if ($env !== null) {
            $_ENV[$key] = $env;
        }

        if ($process !== false) {
            putenv("$key=$process");
        }
    }

    foreach ($this->projects as $base) {
        widgetsCleanup($base);
    }
});

it('shows an app module\'s widget on the dashboard', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('HelloWidget', 'shop.hello', 'Hello box', [
            'render' => '$this->view->renderToString(\'shop::widget/hello\', [\'name\' => \'World\'])',
        ]),
    ]);
    $this->projects[] = $project['base'];

    $response = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin')->get('/admin');
    $body = $response->body();

    expect($response->status())->toBe(200)
        ->and($body)->toContain('<section class="admin-widgets">')
        ->and($body)->toContain('Hello box')
        ->and($body)->toContain('<p class="hello">Hello World</p>')
        ->and(strpos($body, 'Hello box'))->toBeLessThan(strpos($body, 'Registered Sections'));
})->with(WIDGETS_ENGINES);

it('orders widgets by sort order', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('LateWidget', 'shop.late', 'Late box', ['sortOrder' => 50]),
        widget('ShopTiedWidget', 'shop.tied', 'Shop tied box', ['sortOrder' => 10]),
        widget('ExtraTiedWidget', 'extra.tied', 'Extra tied box', ['sortOrder' => 10, 'module' => 'extra']),
        widget('EarlyWidget', 'shop.early', 'Early box', ['sortOrder' => 1]),
    ]);
    $this->projects[] = $project['base'];

    $body = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin')->get('/admin')->body();

    $labels = ['Early box', 'Shop tied box', 'Extra tied box', 'Late box'];
    $positions = array_map(strpos($body, ?), $labels);
    $sorted = $positions;
    sort($sorted);

    expect($positions)->not->toContain(false)
        ->and($positions)->toBe($sorted);
})->with(WIDGETS_ENGINES);

it('hides a widget whose permission the user lacks, without building it', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('OpenWidget', 'shop.open', 'Open box'),
        widget('PricesWidget', 'shop.prices', 'Prices box', ['permission' => 'shop.prices.view']),
        widget('ReportsWidget', 'shop.reports', 'Reports box', ['permission' => 'shop.reports.view']),
    ], ['shop.prices.view', 'shop.reports.view']);
    $this->projects[] = $project['base'];

    $body = TestClient::boot($project['base'])
        ->actingAs(widgetsAdminUser('shop.prices.view'), 'admin')
        ->get('/admin')
        ->body();
    $hidden = "{$project['shop']}\\ReportsWidget";
    $shown = "{$project['shop']}\\PricesWidget";

    expect($body)->toContain('Open box')
        ->and($body)->toContain('Prices box')
        ->and($body)->not->toContain('Reports box')
        ->and($hidden::$constructed)->toBe(0)
        ->and($hidden::$rendered)->toBe(0)
        ->and($shown::$constructed)->toBe(1)
        ->and($shown::$rendered)->toBe(1);
})->with(WIDGETS_ENGINES);

it('shows a widget covered by a wildcard permission', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('SalesWidget', 'shop.sales', 'Sales box', ['permission' => 'reports.sales.view']),
    ], ['reports.sales.view']);
    $this->projects[] = $project['base'];

    $body = TestClient::boot($project['base'])
        ->actingAs(widgetsAdminUser('reports.*'), 'admin')
        ->get('/admin')
        ->body();

    expect($body)->toContain('Sales box');
})->with(WIDGETS_ENGINES);

it('escapes the label and prints the widget\'s HTML as it is', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('MarkupWidget', 'shop.markup', 'Tom & <b>Jerry</b>', [
            'render' => '\'<em class="raw">ok &amp; <i>fine</i></em>\'',
        ]),
    ]);
    $this->projects[] = $project['base'];

    $body = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin')->get('/admin')->body();

    expect($body)->toContain('Tom &amp; &lt;b&gt;Jerry&lt;/b&gt;')
        ->and($body)->not->toContain('<b>Jerry</b>')
        ->and($body)->toContain('<em class="raw">ok &amp; <i>fine</i></em>');
})->with(WIDGETS_ENGINES);

it(
    'keeps the dashboard working in production when a widget throws, and logs the failure',
    function (array $enginePackages): void {
        $project = widgetsProject(
            $enginePackages,
            [
                widget('GoodWidget', 'shop.good', 'Good box'),
                widget('CtorWidget', 'shop.ctor', 'Ctor box', [
                    'constructor' => 'throw new \RuntimeException(\'secret constructor failure\');',
                ]),
                widget('RenderWidget', 'shop.render', 'Render box', [
                    'render' => 'throw new \LogicException(\'secret render failure\')',
                ]),
            ],
            moduleConfig: "    'singletons' => [\\Marko\\Log\\Contracts\\LoggerInterface::class => \\Marko\\Testing\\Fake\\FakeLogger::class],",
        );
        $this->projects[] = $project['base'];

        $client = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin');
        $response = $client->get('/admin');
        $body = $response->body();
        /** @var FakeLogger $logger */
        $logger = $client->application()->container->get(LoggerInterface::class);
        $entries = $logger->entries;
        $messages = [];

        foreach ($entries as $entry) {
            $messages[$entry['context']['widget']] = $entry['message'];
        }

        $file = preg_quote(realpath($project['base']) . '/app/shop/src/', '/');

        expect($response->status())->toBe(200)
            ->and($body)->toContain('Ctor box')
            ->and($body)->toContain('Render box')
            ->and($body)->toContain('<p class="widget-error">This widget could not be loaded</p>')
            ->and($body)->toContain('<p class="body-shop.good">shop.good</p>')
            ->and($body)->toContain('<strong>Shop</strong>')
            ->and($body)->not->toContain('secret constructor failure')
            ->and($body)->not->toContain('secret render failure')
            ->and(array_column($entries, 'level'))->toBe([LogLevel::Error, LogLevel::Error])
            ->and(array_keys($messages))->toEqualCanonicalizing(['shop.ctor', 'shop.render'])
            ->and($messages['shop.ctor'])->toMatch(
                "/^\\[marko\\/admin-panel\\] Dashboard widget 'shop\\.ctor' could not be loaded: RuntimeException: secret constructor failure in {$file}CtorWidget\\.php:\\d+$/",
            )
            ->and($messages['shop.render'])->toMatch(
                "/^\\[marko\\/admin-panel\\] Dashboard widget 'shop\\.render' could not be loaded: LogicException: secret render failure in {$file}RenderWidget\\.php:\\d+$/",
            );
    },
)->with(WIDGETS_ENGINES);

it('shows the exception in development when a widget throws', function (array $enginePackages, string $failure): void {
    $failing = $failure === 'render'
        ? widget('FailingWidget', 'shop.failing', 'Failing box', [
            'render' => 'throw new \LogicException(\'render failure\')',
        ])
        : widget('FailingWidget', 'shop.failing', 'Failing box', [
            'constructor' => 'throw new \RuntimeException(\'constructor failure\');',
        ]);
    $project = widgetsProject($enginePackages, [widget('GoodWidget', 'shop.good', 'Good box'), $failing]);
    $this->projects[] = $project['base'];
    $_ENV['APP_ENV'] = 'development';
    $client = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin');

    try {
        $client->get('/admin');
        $thrown = null;
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    if ($failure === 'render') {
        expect($thrown)->toBeInstanceOf(LogicException::class)
            ->and($thrown->getMessage())->toBe('render failure');

        return;
    }

    expect($thrown)->toBeInstanceOf(AdminException::class)
        ->and($thrown->getPrevious())->toBeInstanceOf(RuntimeException::class)
        ->and($thrown->getPrevious()->getMessage())->toBe('constructor failure');
})->with(WIDGETS_FAILURES);

it('renders the dashboard as before when there are no widgets', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, []);
    $this->projects[] = $project['base'];

    $response = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin')->get('/admin');
    $body = $response->body();

    expect($response->status())->toBe(200)
        ->and($body)->toContain('<h1>Dashboard</h1>')
        ->and($body)->toContain('Registered Sections')
        ->and($body)->toContain('<strong>Shop</strong>')
        ->and($body)->not->toContain('admin-widgets');
})->with(WIDGETS_ENGINES);

it('shows a widget without a permission to every admin', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('OpenWidget', 'shop.open', 'Open box'),
        widget('ClosedWidget', 'shop.closed', 'Closed box', ['permission' => 'shop.closed.view']),
    ], ['shop.closed.view']);
    $this->projects[] = $project['base'];

    $body = TestClient::boot($project['base'])->actingAs(widgetsUser([]), 'admin')->get('/admin')->body();

    expect($body)->toContain('Open box')
        ->and($body)->not->toContain('Closed box');
})->with(WIDGETS_ENGINES);

it(
    'writes the failure to the PHP error log when no logger can be used',
    function (array $enginePackages, string $logger): void {
        $moduleConfig = $logger === 'throwing logger'
            ? "    'bindings' => [\\Marko\\Log\\Contracts\\LoggerInterface::class => function () { throw new \\RuntimeException('logger is broken'); }],"
            : '';
        $project = widgetsProject($enginePackages, [
            widget('GoodWidget', 'shop.good', 'Good box'),
            widget('CtorWidget', 'shop.ctor', 'Ctor box', [
                'constructor' => 'throw new \RuntimeException(\'secret constructor failure\');',
            ]),
        ], moduleConfig: $moduleConfig);
        $errorLog = sys_get_temp_dir() . '/marko-dashboard-widgets-' . bin2hex(random_bytes(6)) . '.log';
        $this->projects[] = $project['base'];
        $this->projects[] = $errorLog;
        $previous = ini_set('error_log', $errorLog);

        try {
            $response = TestClient::boot($project['base'])->actingAs(widgetsAdminUser(), 'admin')->get('/admin');
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $written = (string) file_get_contents($errorLog);

        expect($response->status())->toBe(200)
            ->and($response->body())->toContain('<p class="widget-error">This widget could not be loaded</p>')
            ->and($response->body())->toContain('<p class="body-shop.good">shop.good</p>')
            ->and($written)->toMatch(
                "/\\[marko\\/admin-panel\\] Dashboard widget 'shop\\.ctor' could not be loaded: RuntimeException: secret constructor failure in .*CtorWidget\\.php:\\d+/",
            );

        if ($logger === 'throwing logger') {
            expect($written)->toContain('RuntimeException: logger is broken');
        }
    },
)->with([
    'latte, no logger' => [['view-latte', 'admin-panel-latte'], 'no logger'],
    'latte, throwing logger' => [['view-latte', 'admin-panel-latte'], 'throwing logger'],
    'twig, no logger' => [['view-twig', 'admin-panel-twig'], 'no logger'],
    'twig, throwing logger' => [['view-twig', 'admin-panel-twig'], 'throwing logger'],
]);

it('shows widgets on a boot from the discovery cache', function (array $enginePackages): void {
    $project = widgetsProject($enginePackages, [
        widget('OpenWidget', 'shop.open', 'Open box'),
        widget('PricesWidget', 'shop.prices', 'Prices box', ['permission' => 'shop.prices.view']),
        widget('ReportsWidget', 'shop.reports', 'Reports box', ['permission' => 'shop.reports.view']),
    ], ['shop.prices.view', 'shop.reports.view']);
    $this->projects[] = $project['base'];
    widgetsCompileDiscoveryCache($project['base']);

    $client = TestClient::boot($project['base'])->actingAs(widgetsAdminUser('shop.prices.view'), 'admin');
    $isCached = $client->application()->container->get(CachedDiscovery::class)->isCached();
    $body = $client->get('/admin')->body();

    expect($isCached)->toBeTrue()
        ->and($body)->toContain('<p class="body-shop.open">shop.open</p>')
        ->and($body)->toContain('<p class="body-shop.prices">shop.prices</p>')
        ->and($body)->not->toContain('Reports box');
})->with(WIDGETS_ENGINES);

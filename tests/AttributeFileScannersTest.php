<?php

declare(strict_types=1);

use Marko\Admin\Discovery\AdminSectionDiscovery;
use Marko\Admin\Discovery\DashboardWidgetDiscovery;
use Marko\Authorization\Discovery\GateHookDiscovery;
use Marko\Broadcasting\Discovery\BroadcastChannelDiscovery;
use Marko\Config\Discovery\ConfigSectionDiscovery;
use Marko\Core\Command\CommandDiscovery;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Event\ObserverDiscovery;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Database\Entity\EntityDiscovery;
use Marko\Database\Seed\SeederDiscovery;
use Marko\Filesystem\Discovery\DriverDiscovery;
use Marko\Layout\ComponentCollector;
use Marko\Layout\DiscoveringComponentCollector;
use Marko\Layout\HandleResolver;
use Marko\PageCache\Boot\IdentityBridgeValidator;
use Marko\Routing\Discovery\HttpExceptionResponderDiscovery;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteCollector;
use Marko\View\Discovery\ViewProviderDiscovery;

/**
 * Records which listing a scanner asks for. It lists nothing, so no class is loaded.
 */
class AttributeFileScannerRecordingParser extends ClassFileParser
{
    /** @var list<string> */
    public array $asked = [];

    public function findPhpFiles(
        string $directory,
    ): iterable {
        $this->asked[] = 'findPhpFiles';

        return [];
    }

    public function findPhpFilesWithAttributes(
        string $directory,
    ): iterable {
        $this->asked[] = 'findPhpFilesWithAttributes';

        return [];
    }
}

/**
 * Run a scanner on one module with an empty src directory and report the listings it asked for.
 *
 * @param Closure(ClassFileParser, ModuleManifest, ModuleRepositoryInterface): mixed $scan
 * @return list<string>
 */
function attributeFileScannerListings(
    Closure $scan,
): array {
    $base = sys_get_temp_dir() . '/marko-scanner-listing-' . bin2hex(random_bytes(8));
    mkdir("$base/src", 0755, true);

    $module = new ModuleManifest('acme/shop', '1.0.0', path: $base);
    $moduleRepository = new readonly class ($module) implements ModuleRepositoryInterface
    {
        public function __construct(
            private ModuleManifest $module,
        ) {}

        public function all(): array
        {
            return [$this->module];
        }
    };
    $parser = new AttributeFileScannerRecordingParser();

    try {
        $scan($parser, $module, $moduleRepository);
    } finally {
        rmdir("$base/src");
        rmdir($base);
    }

    return $parser->asked;
}

it('asks for attribute files in every scanner that selects through an attribute', function (Closure $scan): void {
    expect(attributeFileScannerListings($scan))->toBe(['findPhpFilesWithAttributes']);
})->with([
    'observers' => [fn (ClassFileParser $parser, ModuleManifest $module) => new ObserverDiscovery($parser)
        ->discover([$module])],
    'commands' => [fn (ClassFileParser $parser, ModuleManifest $module) => new CommandDiscovery($parser)
        ->discover([$module])],
    'routes' => [fn (ClassFileParser $parser, ModuleManifest $module) => new RouteCollector(
        new PreferenceRegistry(),
        $parser,
    )->collect([$module])],
    'HTTP exception responders' => [
        fn (ClassFileParser $parser, ModuleManifest $module) => new HttpExceptionResponderDiscovery($parser)
            ->discoverInModule($module),
    ],
    'entities' => [fn (ClassFileParser $parser, ModuleManifest $module) => new EntityDiscovery($parser)
        ->discoverInPath("$module->path/src")],
    'seeders' => [fn (ClassFileParser $parser, ModuleManifest $module) => new SeederDiscovery($parser)
        ->discoverInPath("$module->path/src")],
    'config sections' => [fn (ClassFileParser $parser, ModuleManifest $module) => new ConfigSectionDiscovery($parser)
        ->discover([$module])],
    'view providers' => [fn (ClassFileParser $parser, ModuleManifest $module) => new ViewProviderDiscovery($parser)
        ->discover([$module])],
    'gate hooks' => [fn (ClassFileParser $parser, ModuleManifest $module) => new GateHookDiscovery($parser)
        ->discoverInModule($module)],
    'admin sections' => [fn (ClassFileParser $parser, ModuleManifest $module) => new AdminSectionDiscovery($parser)
        ->discoverInModule($module)],
    'dashboard widgets' => [
        fn (ClassFileParser $parser, ModuleManifest $module) => new DashboardWidgetDiscovery($parser)
            ->discoverInModule($module),
    ],
    'broadcast channels' => [
        fn (ClassFileParser $parser, ModuleManifest $module, ModuleRepositoryInterface $moduleRepository) =>
            new BroadcastChannelDiscovery($moduleRepository, $parser)->discover(),
    ],
    'layout components' => [
        fn (ClassFileParser $parser, ModuleManifest $module, ModuleRepositoryInterface $moduleRepository) =>
            new DiscoveringComponentCollector(
                $moduleRepository,
                $parser,
                new ComponentCollector(new HandleResolver(), new RouteCollection()),
            )->collect([], 'default'),
    ],
    'filesystem drivers' => [fn (ClassFileParser $parser, ModuleManifest $module) => new DriverDiscovery($parser)
        ->discover([$module])],
]);

it('asks for every file in a scanner that selects through an interface', function (): void {
    $listings = attributeFileScannerListings(
        function (ClassFileParser $parser, ModuleManifest $module): void {
            new IdentityBridgeValidator($parser)->validate([$module]);
        },
    );

    expect($listings)->toBe(['findPhpFiles']);
});

<?php

declare(strict_types=1);

use Marko\Config\ConfigDiscovery;
use Marko\Config\ConfigLoader;
use Marko\Config\ConfigMerger;
use Marko\Config\ConfigRepository;
use Marko\Routing\RoutingConfig;
use Marko\Testing\Fake\FakeConfigRepository;

describe('RoutingConfig', function (): void {
    it('has no error reporters when none is configured', function (): void {
        $config = new RoutingConfig(new FakeConfigRepository());

        expect($config->errorReporters())->toBeEmpty();
    });

    it('keeps the reporter of a package in any config order', function (bool $packageFirst): void {
        $directory = sys_get_temp_dir() . '/routing-config-' . bin2hex(random_bytes(8));
        mkdir("$directory/package/config", 0755, true);
        mkdir("$directory/root", 0755);
        file_put_contents(
            "$directory/package/config/routing.php",
            '<?php return ' . var_export(['error_reporters' => ['acme' => 'Acme\\Reporter']], true) . ';',
        );

        $routing = dirname(__DIR__);
        $modulePaths = $packageFirst ? ["$directory/package", $routing] : [$routing, "$directory/package"];

        try {
            $discovered = new ConfigDiscovery(new ConfigLoader(), new ConfigMerger())
                ->discover($modulePaths, "$directory/root");
        } finally {
            unlink("$directory/package/config/routing.php");
            rmdir("$directory/package/config");
            rmdir("$directory/package");
            rmdir("$directory/root");
            rmdir($directory);
        }

        $config = new RoutingConfig(new ConfigRepository(['routing' => $discovered['routing']]));

        expect($config->errorReporters())->toBe(['acme' => 'Acme\\Reporter']);
    })->with([
        'package merged before marko/routing' => [true],
        'package merged after marko/routing' => [false],
    ]);
});

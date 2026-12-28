<?php

declare(strict_types=1);

use Marko\Core\Command\CommandDiscovery;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceDiscovery;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoveryCompiler;
use Marko\Core\Discovery\DiscoveryScope;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Discovery\ParsedFiles;
use Marko\Core\Discovery\VendorAttributeFiles;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginDiscovery;

/**
 * Write a module into vendor/ of a temporary project, enable the record for that vendor directory, run
 * the callback on the module, its src directory and its unique namespace, then remove the project.
 *
 * @param array<string, string> $files PHP source after the namespace line, keyed by file name in src/.
 *        `__NS__` in a source stands for the namespace
 */
function vendorScannersWithModule(
    array $files,
    Closure $callback,
): void {
    $root = sys_get_temp_dir() . '/marko_vendor_scanners_' . bin2hex(random_bytes(8));
    $namespace = 'VendorScanners' . bin2hex(random_bytes(8));
    $directory = "$root/vendor/acme/blog/src";
    mkdir($directory, 0755, true);

    foreach ($files as $name => $code) {
        file_put_contents(
            "$directory/$name",
            str_replace('__NS__', $namespace, "<?php\n\nnamespace __NS__;\n\n$code\n"),
        );
    }

    VendorAttributeFiles::enable("$root/vendor");

    try {
        $callback(new ModuleManifest('acme/blog', '1.0.0', path: "$root/vendor/acme/blog"), $directory, $namespace);
    } finally {
        array_map(unlink(?), glob("$directory/*.php"));

        foreach ([$directory, "$root/vendor/acme/blog", "$root/vendor/acme", "$root/vendor", $root] as $path) {
            rmdir($path);
        }
    }
}

function vendorScannersResetState(): void
{
    VendorAttributeFiles::clear();
    DiscoverySkips::clear();
    DiscoveryScope::close();
    ParsedFiles::clear();
}

beforeEach(function (): void {
    vendorScannersResetState();
});

afterEach(function (): void {
    vendorScannersResetState();
});

it('discovers plugins of a covered vendor directory from the record', function (): void {
    $plugin = "use Marko\\Core\\Attributes\\Plugin;\n\n#[Plugin(target: Target::class)]\nclass";

    vendorScannersWithModule(
        ['ListedPlugin.php' => "$plugin ListedPlugin {}", 'UnlistedPlugin.php' => "$plugin UnlistedPlugin {}"],
        function (ModuleManifest $module, string $directory, string $namespace): void {
            VendorAttributeFiles::record($directory, ["$directory/ListedPlugin.php"]);

            $definitions = new PluginDiscovery()->discoverInModule($module);

            expect(array_map(fn (PluginDefinition $definition): string => $definition->pluginClass, $definitions))
                ->toBe(["$namespace\\ListedPlugin"]);
        },
    );
});

it('discovers preferences of a covered vendor directory from the record', function (): void {
    $preference = "use Marko\\Core\\Attributes\\Preference;\n\n#[Preference(replaces:";

    vendorScannersWithModule(
        [
            'FirstTarget.php' => 'class FirstTarget {}',
            'SecondTarget.php' => 'class SecondTarget {}',
            'ListedPreference.php' => "$preference FirstTarget::class)]\nclass ListedPreference {}",
            'UnlistedPreference.php' => "$preference SecondTarget::class)]\nclass UnlistedPreference {}",
        ],
        function (ModuleManifest $module, string $directory, string $namespace): void {
            // The temporary module has no autoloader, and a Preference may only replace a class that exists
            require_once "$directory/FirstTarget.php";
            require_once "$directory/SecondTarget.php";
            VendorAttributeFiles::record($directory, ["$directory/ListedPreference.php"]);

            $records = new PreferenceDiscovery()->discoverInModule($module);

            expect(array_map(fn (PreferenceRecord $record): string => $record->replacement, $records))
                ->toBe(["$namespace\\ListedPreference"]);
        },
    );
});

it('builds the same list whichever scanner asks first', function (): void {
    vendorScannersWithModule(
        [
            'Target.php' => 'class Target {}',
            'Replacement.php' => "use Marko\\Core\\Attributes\\Preference;\n\n"
                . "#[Preference(replaces: Target::class)]\nclass Replacement {}",
            // Listed, although the preference scan does not select it
            'Unrelated.php' => "#[\\AllowDynamicProperties]\nclass Unrelated {}",
        ],
        function (ModuleManifest $module, string $directory): void {
            require_once "$directory/Target.php";
            $vendorPath = dirname($module->path, 2);

            new PreferenceDiscovery()->discoverInModule($module);
            $builtByPreferences = VendorAttributeFiles::find($directory);

            VendorAttributeFiles::clear();
            VendorAttributeFiles::enable($vendorPath);

            new CommandDiscovery(new ClassFileParser())->discover([$module]);
            $builtByCommands = VendorAttributeFiles::find($directory);

            expect($builtByPreferences)->toContain("$directory/Unrelated.php")
                ->toContain("$directory/Replacement.php")
                ->toHaveCount(2)
                ->and($builtByCommands)->toBe($builtByPreferences);
        },
    );
});

it('compiles the discovery cache from every vendor file when the record leaves one out', function (): void {
    $plugin = "use Marko\\Core\\Attributes\\Plugin;\n\n#[Plugin(target: Target::class)]\nclass";

    vendorScannersWithModule(
        [
            'Target.php' => 'class Target {}',
            'ListedPlugin.php' => "$plugin ListedPlugin {}",
            'UnlistedPlugin.php' => "$plugin UnlistedPlugin {}",
            // Left out too: the preference scan comes first, so it must run live as well
            'Replaced.php' => 'class Replaced {}',
            'UnlistedPreference.php' => "use Marko\\Core\\Attributes\\Preference;\n\n"
                . "#[Preference(replaces: Replaced::class)]\nclass UnlistedPreference {}",
        ],
        function (ModuleManifest $module, string $directory, string $namespace): void {
            require_once "$directory/Target.php";
            require_once "$directory/Replaced.php";
            VendorAttributeFiles::record($directory, ["$directory/ListedPlugin.php"]);

            $payload = new DiscoveryCompiler(new Container())->compile([$module]);

            $plugins = array_map(
                fn (PluginDefinition $definition): string => $definition->pluginClass,
                $payload['plugins'],
            );
            sort($plugins);

            $preferences = array_map(
                fn (PreferenceRecord $record): string => $record->replacement,
                $payload['preferences'],
            );

            expect($plugins)->toBe(["$namespace\\ListedPlugin", "$namespace\\UnlistedPlugin"])
                ->and($preferences)->toBe(["$namespace\\UnlistedPreference"]);
        },
    );
});

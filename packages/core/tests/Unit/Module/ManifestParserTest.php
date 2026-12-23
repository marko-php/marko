<?php

declare(strict_types=1);

use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\OtherPlugins;

/**
 * Creates a temp module directory with composer.json and returns the path.
 *
 * @param array<string, string> $require
 */
function createTempModuleDir(
    array $require,
): string {
    $tmpDir = sys_get_temp_dir() . '/marko-test-manifest-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    file_put_contents($tmpDir . '/composer.json', json_encode([
        'name' => 'vendor/test-module',
        'require' => $require,
    ]));

    return $tmpDir;
}

function removeTempModuleDir(
    string $tmpDir,
): void {
    array_map('unlink', glob($tmpDir . '/*'));
    rmdir($tmpDir);
}

function parseModuleRequire(
    array $require,
): ModuleManifest {
    $tmpDir = createTempModuleDir($require);
    $manifest = (new ManifestParser())->parse($tmpDir);
    removeTempModuleDir($tmpDir);

    return $manifest;
}

/**
 * Parses a module whose module.php holds the given body, and returns its manifest.
 */
function parseModulePhpManifest(
    string $body,
): ModuleManifest {
    $tmpDir = createTempModuleDir([]);
    file_put_contents($tmpDir . '/module.php', $body);

    try {
        return (new ManifestParser())->parse($tmpDir);
    } finally {
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);
    }
}

/**
 * Parses a module whose module.php returns the given array, and returns the plugin exception it throws.
 */
function parseModulePluginError(
    string $entries,
): ?PluginException {
    try {
        parseModulePhpManifest("<?php return [$entries];");
    } catch (PluginException $e) {
        return $e;
    }

    return null;
}

/**
 * Parses a module whose module.php holds the given body, and returns the exception it throws.
 *
 * @return array{exception: ?ModuleException, path: string}
 */
function parseModulePhpBody(
    string $body,
): array {
    $tmpDir = createTempModuleDir([]);
    file_put_contents($tmpDir . '/module.php', $body);

    try {
        (new ManifestParser())->parse($tmpDir);
        $exception = null;
    } catch (ModuleException $e) {
        $exception = $e;
    } finally {
        unlink($tmpDir . '/module.php');
        removeTempModuleDir($tmpDir);
    }

    return ['exception' => $exception, 'path' => $tmpDir . '/module.php'];
}

describe('ManifestParser unknown module.php keys', function (): void {
    it(
        'throws when module.php contains an unknown key and names the key and the module.php path in the message',
        function (): void {
            ['exception' => $exception, 'path' => $path] = parseModulePhpBody("<?php return ['widgets' => []];");

            expect($exception)->toBeInstanceOf(ModuleException::class)
                ->and($exception->getMessage())->toContain("'widgets'")
                ->and($exception->getMessage())->toContain($path);
        },
    );

    it('lists fallbacks among the valid keys and suggests it for a misspelled key', function (): void {
        ['exception' => $exception] = parseModulePhpBody("<?php return ['widgets' => []];");
        ['exception' => $misspelled] = parseModulePhpBody("<?php return ['fallback' => []];");

        expect($exception->getSuggestion())->toContain(
            'enabled, sequence, bindings, fallbacks, singletons, boot, globalMiddleware, discovery, shutdown, arguments, '
            . 'plugins, disabledPlugins, enabledPlugins',
        )
            ->and($misspelled->getMessage())->toContain("did you mean 'fallbacks'?");
    });

    it('suggests the closest valid key in the message for a misspelled key', function (): void {
        ['exception' => $exception] = parseModulePhpBody("<?php return ['binding' => []];");
        ['exception' => $unrelated] = parseModulePhpBody("<?php return ['widgets' => []];");

        expect($exception->getMessage())->toContain("did you mean 'bindings'?")
            ->and($unrelated->getMessage())->not->toContain('did you mean');
    });

    it(
        'points to bindings and the Preference attribute when module.php contains a preferences key',
        function (): void {
            ['exception' => $exception] = parseModulePhpBody("<?php return ['preferences' => []];");

            expect($exception->getMessage())->toContain("'preferences'")
                ->and($exception->getMessage())->toContain('bindings')
                ->and($exception->getMessage())->toContain('#[Preference(replaces: ...)]');
        },
    );

    it('throws a ModuleException when module.php contains an entry without a key', function (): void {
        ['exception' => $exception, 'path' => $path] = parseModulePhpBody('<?php return [stdClass::class];');

        expect($exception)->toBeInstanceOf(ModuleException::class)
            ->and($exception->getMessage())->toContain($path)
            ->and($exception->getMessage())->toContain('without a key');
    });

    it('accepts a module.php that uses every known key', function (): void {
        $manifest = parseModulePhpManifest(<<<'PHP'
            <?php return [
                'enabled' => true,
                'sequence' => ['after' => ['acme/core']],
                'bindings' => [],
                'fallbacks' => [],
                'singletons' => [],
                'boot' => fn (): null => null,
                'globalMiddleware' => [],
                'discovery' => [],
                'shutdown' => fn (): null => null,
                'arguments' => [],
                'plugins' => [],
                'disabledPlugins' => [],
                'enabledPlugins' => [],
            ];
            PHP);

        expect($manifest->enabled)->toBeTrue()
            ->and($manifest->after)->toBe(['acme/core']);
    });
});

describe('ManifestParser fallbacks', function (): void {
    it('reads fallbacks from module.php', function (): void {
        $manifest = parseModulePhpManifest("<?php return ['fallbacks' => ['A' => 'B', 'C' => fn (): string => 'd']];");

        expect($manifest->fallbacks['A'])->toBe('B')
            ->and($manifest->fallbacks['C'])->toBeInstanceOf(Closure::class);
    });

    it('has no fallbacks when module.php does not declare any', function (): void {
        $manifest = parseModulePhpManifest("<?php return ['bindings' => []];");

        expect($manifest->fallbacks)->toBeEmpty();
    });
});

describe('ManifestParser', function (): void {
    it('does not drop a phpunit/phpunit requirement', function (): void {
        $manifest = parseModuleRequire(['phpunit/phpunit' => '^11.0']);

        expect($manifest->require)->toHaveKey('phpunit/phpunit');
    });

    it('does not drop a phpstan/phpstan requirement', function (): void {
        $manifest = parseModuleRequire(['phpstan/phpstan' => '^2.0']);

        expect($manifest->require)->toHaveKey('phpstan/phpstan');
    });

    it('drops the exact php platform requirement', function (): void {
        $manifest = parseModuleRequire(['php' => '>=8.5']);

        expect($manifest->require)->not->toHaveKey('php');
    });

    it('drops the php-64bit platform requirement', function (): void {
        $manifest = parseModuleRequire(['php-64bit' => '>=8.5']);

        expect($manifest->require)->not->toHaveKey('php-64bit');
    });

    it('drops ext-* requirements', function (): void {
        $manifest = parseModuleRequire(['ext-json' => '*', 'ext-mbstring' => '*']);

        expect($manifest->require)->not->toHaveKey('ext-json')
            ->and($manifest->require)->not->toHaveKey('ext-mbstring');
    });

    it('drops lib-* requirements', function (): void {
        $manifest = parseModuleRequire(['lib-curl' => '*', 'lib-openssl' => '*']);

        expect($manifest->require)->not->toHaveKey('lib-curl')
            ->and($manifest->require)->not->toHaveKey('lib-openssl');
    });

    it('keeps marko/* module requirements', function (): void {
        $manifest = parseModuleRequire([
            'php' => '>=8.5',
            'ext-json' => '*',
            'lib-curl' => '*',
            'marko/core' => '^1.0',
            'marko/routing' => '^1.0',
            'psr/log' => '^3.0',
        ]);

        expect($manifest->require)->toHaveKey('marko/core')
            ->and($manifest->require)->toHaveKey('marko/routing')
            ->and($manifest->require)->toHaveKey('psr/log')
            ->and($manifest->require)->not->toHaveKey('php')
            ->and($manifest->require)->not->toHaveKey('ext-json')
            ->and($manifest->require)->not->toHaveKey('lib-curl');
    });
});

it(
    'names the stream reason and keeps the StreamException as previous when the manifest file cannot be read',
    function (): void {
        $dir = sys_get_temp_dir() . '/marko-manifest-unreadable-' . bin2hex(random_bytes(8));
        mkdir($dir, 0755, true);
        $composerPath = $dir . '/composer.json';
        file_put_contents($composerPath, '{"name": "vendor/test-module"}');
        chmod($composerPath, 0000);
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;

            return true;
        });

        try {
            (new ManifestParser())->parse($dir);
            $caught = null;
        } catch (ModuleException $e) {
            $caught = $e;
        } finally {
            restore_error_handler();
            chmod($composerPath, 0644);
            unlink($composerPath);
            rmdir($dir);
        }

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain('Permission denied')
            ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class)
            ->and($errors)->toBeEmpty();
    },
)->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

describe('ManifestParser plugin keys', function (): void {
    it('reads plugins, disabledPlugins and enabledPlugins from module.php', function (): void {
        $manifest = parseModulePhpManifest(<<<'PHP'
            <?php return [
                'plugins' => [
                    'Acme\OrderService' => [
                        'place' => [
                            'before' => ['Acme\FraudCheck', Marko\Core\Plugin\OtherPlugins::class],
                            'after' => [Marko\Core\Plugin\OtherPlugins::class, 'Acme\Receipt'],
                            'disabled' => ['Acme\GiftNote'],
                            'enabled' => ['Acme\Loyalty'],
                        ],
                    ],
                ],
                'disabledPlugins' => ['Acme\Tracking'],
                'enabledPlugins' => ['Acme\Points'],
            ];
            PHP);
        $empty = parseModulePhpManifest('<?php return [];');
        $emptyMethod = parseModulePhpManifest("<?php return ['plugins' => ['Acme\\Service' => ['ship' => []]]];");

        expect($manifest->plugins)->toBe([
            'Acme\OrderService' => [
                'place' => [
                    'before' => ['Acme\FraudCheck', OtherPlugins::class],
                    'after' => [OtherPlugins::class, 'Acme\Receipt'],
                    'disabled' => ['Acme\GiftNote'],
                    'enabled' => ['Acme\Loyalty'],
                ],
            ],
        ])
            ->and($manifest->disabledPlugins)->toBe(['Acme\Tracking'])
            ->and($manifest->enabledPlugins)->toBe(['Acme\Points'])
            ->and($emptyMethod->plugins)->toBe(['Acme\\Service' => ['ship' => []]])
            ->and($empty->plugins)->toBeEmpty()
            ->and($empty->disabledPlugins)->toBeEmpty()
            ->and($empty->enabledPlugins)->toBeEmpty();
    });

    it('strips a leading backslash from class names in the plugin keys', function (): void {
        $manifest = parseModulePhpManifest(<<<'PHP'
            <?php return [
                'plugins' => [
                    '\Acme\OrderService' => [
                        'place' => [
                            'before' => ['\Acme\FraudCheck', '\Marko\Core\Plugin\OtherPlugins'],
                            'after' => ['\Acme\Receipt'],
                            'disabled' => ['\Acme\GiftNote'],
                            'enabled' => ['\Acme\Loyalty'],
                        ],
                    ],
                ],
                'disabledPlugins' => ['\Acme\Tracking'],
                'enabledPlugins' => ['\Acme\Points'],
            ];
            PHP);

        expect($manifest->plugins)->toBe([
            'Acme\\OrderService' => [
                'place' => [
                    'before' => ['Acme\\FraudCheck', OtherPlugins::class],
                    'after' => ['Acme\\Receipt'],
                    'disabled' => ['Acme\\GiftNote'],
                    'enabled' => ['Acme\\Loyalty'],
                ],
            ],
        ])
            ->and($manifest->disabledPlugins)->toBe(['Acme\\Tracking'])
            ->and($manifest->enabledPlugins)->toBe(['Acme\\Points']);
    });

    it('throws when a plugins entry is not shaped as class, method, then lists', function (): void {
        $service = "'Acme\\Service'";
        $place = "$service => ['place' => ";
        $cases = [
            // module.php entry, expected in the message, expected in the line to write
            ["'plugins' => 'x'", "'plugins' must be an array, string given", "'plugins' => ["],
            ["'plugins' => ['Acme\\Service']", "each key of 'plugins' must be a target class name", "'plugins' => ["],
            ["'plugins' => ['' => []]", "each key of 'plugins' must be a target class name", "'plugins' => ["],
            ["'plugins' => ['\\\\' => []]", "each key of 'plugins' must be a target class name", "'plugins' => ["],
            ["'plugins' => [$service => 'x']", "'Acme\\Service' must be an array keyed by method name", '\\Acme\\Service::class => ['],
            ["'plugins' => [$service => ['Acme\\FraudCheck']]", "'Acme\\Service' must be keyed by method name", '\\Acme\\Service::class => ['],
            ["'plugins' => [$service => ['' => []]]", "'Acme\\Service' must be keyed by method name", '\\Acme\\Service::class => ['],
            ["'plugins' => [$place 'x']]", "'Acme\\Service::place()' must be an array", "['place' => ['before' => ["],
            ["'plugins' => [$place ['before' => 'x']]]", "'before' for 'Acme\\Service::place()'", "'before' => ["],
            ["'plugins' => [$place ['after' => ['a' => 'x']]]]", "'after' for 'Acme\\Service::place()'", "'after' => ["],
            ["'plugins' => [$place ['disabled' => [fn () => 1]]]]", "'disabled' for 'Acme\\Service::place()'", "'disabled' => ["],
            ["'plugins' => [$place ['enabled' => ['']]]]", "'enabled' for 'Acme\\Service::place()'", "'enabled' => ["],
            ["'disabledPlugins' => 'x'", "'disabledPlugins' must be a list", "'disabledPlugins' => ["],
            ["'enabledPlugins' => [1]", "'enabledPlugins' must be a list", "'enabledPlugins' => ["],
            ["'plugins' => ['\\Acme\\Service' => [], $service => []]", "'Acme\\Service' is a key of 'plugins' twice", '\\Acme\\Service::class => ['],
        ];

        foreach ($cases as [$entry, $problem, $line]) {
            $exception = parseModulePluginError($entry);

            expect($exception)->toBeInstanceOf(PluginException::class, $entry)
                ->and($exception->getMessage())->toContain('vendor/test-module')
                ->and($exception->getMessage())->toContain($problem)
                ->and($exception->getSuggestion())->toContain($line);
        }
    });

    it('throws for an unknown key under a method and names the valid ones', function (): void {
        $unknown = parseModulePluginError("'plugins' => ['Acme\\Service' => ['place' => ['befor' => []]]]");
        $withoutKey = parseModulePluginError("'plugins' => ['Acme\\Service' => ['place' => ['Acme\\Fraud']]]");

        expect($unknown)->toBeInstanceOf(PluginException::class)
            ->and($unknown->getMessage())->toContain('vendor/test-module')
            ->and($unknown->getMessage())->toContain("unknown key 'befor' for 'Acme\\Service::place()'")
            ->and($unknown->getMessage())->toContain('valid keys are: before, after, disabled, enabled')
            ->and($unknown->getSuggestion())->toContain("['place' => ['before' => [")
            ->and($withoutKey)->toBeInstanceOf(PluginException::class)
            ->and($withoutKey->getMessage())->toContain("unknown key '0' for 'Acme\\Service::place()'")
            ->and($withoutKey->getMessage())->toContain('valid keys are: before, after, disabled, enabled');
    });

    it('accepts a list without the marker because only the winning list is checked', function (): void {
        $manifest = parseModulePhpManifest(<<<'PHP'
            <?php return [
                'plugins' => [
                    'Acme\\OrderService' => [
                        'place' => [
                            'before' => ['Acme\\FraudCheck'],
                            'after' => [
                                Marko\Core\Plugin\OtherPlugins::class,
                                'Acme\\Receipt',
                                Marko\Core\Plugin\OtherPlugins::class,
                                'Acme\\Receipt',
                            ],
                        ],
                    ],
                ],
            ];
            PHP);

        expect($manifest->plugins['Acme\\OrderService']['place']['before'])->toBe(['Acme\\FraudCheck'])
            ->and($manifest->plugins['Acme\\OrderService']['place']['after'])->toHaveCount(4);
    });

    it('throws when the marker is in a disabled or enabled list', function (): void {
        $marker = "'\\\\Marko\\\\Core\\\\Plugin\\\\OtherPlugins'";
        $place = "'plugins' => ['Acme\\Service' => ['place' => ";
        $cases = [
            // module.php entry, expected in the message, expected in the line to write
            ["$place ['disabled' => [$marker]]]]", "'disabled' for 'Acme\\Service::place()'", "'disabled' => [MyPlugin::class]"],
            ["$place ['enabled' => [$marker]]]]", "'enabled' for 'Acme\\Service::place()'", "'enabled' => [MyPlugin::class]"],
            ["'disabledPlugins' => [$marker]", "'disabledPlugins'", "'disabledPlugins' => [MyPlugin::class]"],
            ["'enabledPlugins' => [$marker]", "'enabledPlugins'", "'enabledPlugins' => [MyPlugin::class]"],
        ];

        foreach ($cases as [$entry, $subject, $line]) {
            $exception = parseModulePluginError($entry);

            expect($exception)->toBeInstanceOf(PluginException::class, $entry)
                ->and($exception->getMessage())->toContain('vendor/test-module')
                ->and($exception->getMessage())->toContain($subject)
                ->and($exception->getMessage())->toContain('cannot contain OtherPlugins')
                ->and($exception->getSuggestion())->toContain($line);
        }
    });
});

it('shows the general example for an entry without a method name after a valid entry', function (): void {
    $exception = parseModulePluginError(
        "'plugins' => ['Acme\\Service' => ['cancel' => ['disabled' => ['Acme\\Fraud']], 'Acme\\Receipt']]",
    );

    expect($exception)->toBeInstanceOf(PluginException::class)
        ->and($exception->getMessage())->toContain("'Acme\\Service' must be keyed by method name")
        ->and($exception->getSuggestion())->toContain(
            "'plugins' => [\\Acme\\Service::class => ['method' => ['before' => [MyPlugin::class, OtherPlugins::class]]]]",
        );
});

it('says the method name is missing when a timing is written directly under the class', function (): void {
    foreach (['before', 'after', 'disabled', 'enabled'] as $timing) {
        $exception = parseModulePluginError("'plugins' => ['Acme\\Service' => ['$timing' => ['Acme\\Fraud']]]");
        $classNames = in_array($timing, ['before', 'after'], true)
            ? 'MyPlugin::class, OtherPlugins::class'
            : 'MyPlugin::class';

        expect($exception)->toBeInstanceOf(PluginException::class, $timing)
            ->and($exception->getMessage())->toContain(
                "'$timing' is written directly under 'Acme\\Service': the method name is missing between the class "
                    . "and '$timing'",
            )
            ->and($exception->getSuggestion())->toContain(
                "'plugins' => [\\Acme\\Service::class => ['method' => ['$timing' => [$classNames]]]]",
            );
    }
});

it('accepts a target method that is named like a timing', function (): void {
    $manifest = parseModulePhpManifest(
        "<?php return ['plugins' => ['Acme\\Service' => ['before' => ['before' => ['Acme\\Fraud']]]]];",
    );

    expect($manifest->plugins['Acme\\Service']['before']['before'])->toBe(['Acme\\Fraud']);
});
